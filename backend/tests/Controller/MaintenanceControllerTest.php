<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Service\Ingestion\Refresh\RefreshRunner\RefreshRunner;
use App\Service\Outbound\Fetch\Model\FetchResponseModel;
use App\Tests\Support\DuplicateKeyViolation;
use App\Tests\Support\FlushFailingEntityManager;
use App\Tests\Support\RefreshFetchers;
use App\Tests\Support\RefreshRunners;
use App\Tests\Support\StubFeedFetcher;
use App\Tests\Support\StubPassFetcher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;

final class MaintenanceControllerTest extends WebTestCase
{
    /**
     * Subscribed, not just persisted: `/maintenance/refresh` always prunes, so an unsubscribed feed would be swept
     * before this test's fetcher stub ever sees it.
     */
    private function feedFor(KernelBrowser $client, string $url): Feed
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $feed = new Feed($url);
        $feed->scheduleNextFetchAt(new \DateTimeImmutable('-1 hour'));
        $entityManager->persist($feed);
        $subscriber = new User('maintenance-fixture-subscriber@example.com', new \DateTimeImmutable());
        $entityManager->persist($subscriber);
        $entityManager->persist(new Subscription($subscriber, $feed, new \DateTimeImmutable()));
        $entityManager->flush();

        return $feed;
    }

    public function testRejectsMissingToken(): void
    {
        $client = self::createClient();
        $client->request('POST', '/maintenance/refresh');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testRejectsWrongToken(): void
    {
        $client = self::createClient();
        $client->request('POST', '/maintenance/refresh?token=wrong');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testRefreshesWithValidToken(): void
    {
        $client = self::createClient();
        $feed = $this->feedFor($client, 'https://maint.example.com/feed');

        $passes = new StubPassFetcher();
        $passes->willReturn($feed->getUrl(), FetchResponseModel::notModified($feed->getUrl(), false, null, null));
        RefreshFetchers::install(self::getContainer(), $passes, 'https://maint.example.com');

        // token from .env.test
        $client->request('POST', '/maintenance/refresh?token=test-maintenance-token');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        /** @var array{status: string, notModified: int} $payload */
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('completed', $payload['status']);
        self::assertSame(1, $payload['notModified']);
    }

    public function testAcceptsTokenViaHeader(): void
    {
        $client = self::createClient();
        $feed = $this->feedFor($client, 'https://maint.example.com/feed');

        $passes = new StubPassFetcher();
        $passes->willReturn($feed->getUrl(), FetchResponseModel::notModified($feed->getUrl(), false, null, null));
        RefreshFetchers::install(self::getContainer(), $passes, 'https://maint.example.com');

        $client->request('POST', '/maintenance/refresh', server: [
            'HTTP_X_MAINTENANCE_TOKEN' => 'test-maintenance-token',
        ]);

        self::assertResponseIsSuccessful();
    }

    public function testRejectsWrongTokenInHeader(): void
    {
        $client = self::createClient();
        $client->request('POST', '/maintenance/refresh', server: [
            'HTTP_X_MAINTENANCE_TOKEN' => 'nope',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testGetMethodIsNotAllowed(): void
    {
        $client = self::createClient();
        $client->request('GET', '/maintenance/refresh?token=test-maintenance-token');

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function testBusyReturnsConflict(): void
    {
        $client = self::createClient();
        $this->feedFor($client, 'https://maint.example.com/feed');

        /** @var LockFactory $lockFactory */
        $lockFactory = self::getContainer()->get(LockFactory::class);
        $lock = $lockFactory->createLock('feed-refresh');
        self::assertTrue($lock->acquire());

        $client->request('POST', '/maintenance/refresh?token=test-maintenance-token');

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $lock->release();
    }

    public function testAnAbortedRefreshReturnsServerError(): void
    {
        $client = self::createClient();
        $feed = $this->feedFor($client, 'https://maint.example.com/feed');

        $passes = new StubPassFetcher();
        $passes->willReturn(
            $feed->getUrl(),
            FetchResponseModel::fetched(
                $feed->getUrl(),
                false,
                /** @lang TEXT */ '<?xml version="1.0"?><rss version="2.0"><channel><title>F</title>'
                    . '<item><title>Post</title><link>https://maint.example.com/p</link><guid>g-1</guid></item>'
                    . '</channel></rss>',
                null,
                null,
            ),
        );
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $failingEntityManager = new FlushFailingEntityManager(
            $entityManager,
            thrown: DuplicateKeyViolation::exception(),
        );
        self::getContainer()->set(
            RefreshRunner::class,
            RefreshRunners::fromContainer(self::getContainer(), $entityManager, new MockClock())
                ->flushingThrough($failingEntityManager)
                ->build($passes, new StubFeedFetcher()),
        );

        $client->request('POST', '/maintenance/refresh?token=test-maintenance-token');

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        /** @var array{status: string} $payload */
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('aborted', $payload['status']);
    }

    public function testUnknownActionIs404(): void
    {
        $client = self::createClient();
        $client->request('POST', '/maintenance/wipe-everything?token=test-maintenance-token');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testRecommendationSweepRejectsMissingToken(): void
    {
        $client = self::createClient();
        $client->request('POST', '/maintenance/recommendations/sweep');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        // The body shape matters, not just the status: the guard's rejection
        // carries the `error` field the caller reads.
        self::assertSame(
            ['error' => 'forbidden'],
            json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testRecommendationSweepRunsWithValidToken(): void
    {
        $client = self::createClient();

        $client->request('POST', '/maintenance/recommendations/sweep', server: [
            'HTTP_X_MAINTENANCE_TOKEN' => 'test-maintenance-token',
        ]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        // Shape, not counts: the shared database may hold other classes' runs. Untyped on purpose, so PHPStan keeps
        // the assertIsInt() calls below, which are this test's point.
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsInt($payload['startedRuns']);
        self::assertIsInt($payload['advancedRuns']);
        self::assertIsInt($payload['activeRuns']);
    }

    public function testRecommendationSweepGetMethodIsNotAllowed(): void
    {
        $client = self::createClient();
        $client->request('GET', '/maintenance/recommendations/sweep?token=test-maintenance-token');

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function testLinkCardDrainRejectsMissingToken(): void
    {
        $client = self::createClient();
        $client->request('POST', '/maintenance/link-cards/drain');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(
            ['error' => 'forbidden'],
            json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testLinkCardDrainGetMethodIsNotAllowed(): void
    {
        $client = self::createClient();
        $client->request('GET', '/maintenance/link-cards/drain?token=test-maintenance-token');

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function testLinkCardDrainRunsWithValidToken(): void
    {
        $client = self::createClient();

        $client->request('POST', '/maintenance/link-cards/drain', server: [
            'HTTP_X_MAINTENANCE_TOKEN' => 'test-maintenance-token',
        ]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['completed', 'caughtUp'], array_keys($payload));
        self::assertIsInt($payload['completed']);
        self::assertIsBool($payload['caughtUp']);
    }

    public function testTickRejectsMissingToken(): void
    {
        $client = self::createClient();
        $client->request('POST', '/maintenance/tick');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(
            ['error' => 'forbidden'],
            json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testTickGetMethodIsNotAllowed(): void
    {
        $client = self::createClient();
        $client->request('GET', '/maintenance/tick?token=test-maintenance-token');

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }

    public function testTickReturnsBothHalvesWithValidToken(): void
    {
        $client = self::createClient();
        $feed = $this->feedFor($client, 'https://maint.example.com/feed');

        $passes = new StubPassFetcher();
        $passes->willReturn($feed->getUrl(), FetchResponseModel::notModified($feed->getUrl(), false, null, null));
        RefreshFetchers::install(self::getContainer(), $passes, 'https://maint.example.com');

        $client->request('POST', '/maintenance/tick', server: [
            'HTTP_X_MAINTENANCE_TOKEN' => 'test-maintenance-token',
        ]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            [
                'refresh',
                'recommendations',
                'digests',
                'imageVerification',
                'linkCards',
                'linkResolutions',
                'transcripts',
                'profileImages',
                'hiddenProfiles',
                'savedSearchMemberships',
                'rules',
                'yourStream',
                'privateFeedSync',
                'notificationPoll',
                'trending',
                'yourStreamWords',
                'storyAi',
                'plannerStatistics',
                'socialCaches',
                'listPages',
                'digestImages',
                'epubExports',
                'logShipping',
            ],
            array_keys($payload),
        );
        /** @var array<string, mixed> $refresh */
        $refresh = $payload['refresh'];
        self::assertSame('completed', $refresh['status']);
        /** @var array<string, mixed> $recommendations */
        $recommendations = $payload['recommendations'];
        self::assertIsInt($recommendations['activeRuns']);
        self::assertSame(['steps' => 0, 'finished' => 0], $payload['epubExports']);
        /** @var array<string, mixed> $logShipping */
        $logShipping = $payload['logShipping'];
        self::assertIsInt($logShipping['shipped']);
        self::assertIsInt($logShipping['failed']);
    }
}
