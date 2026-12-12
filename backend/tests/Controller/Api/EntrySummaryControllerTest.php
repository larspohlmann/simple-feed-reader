<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\SummarySettings;
use App\Entity\User;
use App\Service\Curation\Ai\Exception\ProviderRejectedRequestException;
use App\Service\Curation\Ai\Exception\ProviderUnreachableException;
use App\Service\Curation\Ai\Exception\RetryableProviderException;
use App\Service\Curation\Recommendation\Run\Model\CallProgressModel;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\ServerSentEvents;
use App\Tests\Support\StubChatClient;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class EntrySummaryControllerTest extends ApiTestCase
{
    /** Must match framework.rate_limiter.summary.limit in rate_limiter.yaml. */
    private const int SUMMARY_LIMIT = 30;

    private KernelBrowser $client;
    private User $user;
    private Entry $entry;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $rateLimiterCache = self::getContainer()->get('test.cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterCache);
        $rateLimiterCache->clear();
        $this->user = $this->factory()->create('entry-summary@example.com');
        RecommendationRunFixtures::fromContainer(self::getContainer())->seedReadyAiSettingsFor($this->user, 'qwen3');
        $this->entry = $this->seedEntry($this->user);
    }

    public function testStreamsTheGrowingTextThenTheSavedSummary(): void
    {
        $this->chat()->queueStreamedReply(
            new CallProgressModel('One.', 10),
            new CallProgressModel('One. Two.', 20),
            new CallProgressModel('One. Two.', 30, 'stop'),
        );

        $this->requestSummary($this->entry);

        $response = $this->client->getResponse();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringStartsWith('text/event-stream', (string) $response->headers->get('Content-Type'));
        self::assertSame('no', $response->headers->get('X-Accel-Buffering'));
        $events = ServerSentEvents::parse($this->body());
        self::assertSame(['delta', 'delta', 'done'], array_column($events, 'event'));
        self::assertSame(['text' => 'One.'], $events[0]['data']);
        self::assertSame(['text' => 'One. Two.'], $events[1]['data']);
        self::assertSame('One. Two.', $events[2]['data']['text']);
        self::assertSame('reader', $events[2]['data']['source']);

        $this->client->request('GET', '/api/entries/' . $this->entry->requireId(), server: $this->headers());
        $summary = $this->payload($this->client)['aiSummary'];
        self::assertIsArray($summary);
        self::assertSame('One. Two.', $summary['text']);
    }

    public function testAGrowthCarryingInvalidUtf8IsStillSent(): void
    {
        $this->chat()->queueStreamedReply(
            new CallProgressModel("One. \xC3", 10),
            new CallProgressModel('One. Two.', 20, 'stop'),
        );

        $this->requestSummary($this->entry);

        $events = ServerSentEvents::parse($this->body());
        self::assertSame(['delta', 'delta', 'done'], array_column($events, 'event'));
        self::assertSame(['text' => "One. \u{FFFD}"], $events[0]['data']);
    }

    public function testALeadingThinkingBlockIsNotStreamed(): void
    {
        $this->chat()->queueStreamedReply(
            new CallProgressModel('<thi', 5),
            new CallProgressModel('<think>abc', 10),
            new CallProgressModel('<think>abc</think>', 15),
            new CallProgressModel('<think>abc</think>Hello', 20, 'stop'),
        );

        $this->requestSummary($this->entry);

        $events = ServerSentEvents::parse($this->body());
        self::assertSame(['delta', 'done'], array_column($events, 'event'));
        self::assertSame(['text' => 'Hello'], $events[0]['data']);
    }

    public function testFeatureOffIsAProblemBeforeTheStream(): void
    {
        $settings = new SummarySettings($this->user);
        $settings->update(null, false);
        $this->entityManager()->persist($settings);
        $this->entityManager()->flush();

        $this->requestSummary($this->entry);

        $this->assertRejected($this->client, Response::HTTP_CONFLICT);
        self::assertSame('summaries_unavailable', $this->payload($this->client)['type']);
        self::assertSame(0, $this->summaryRunCount());
    }

    public function testAnotherUsersEntryIsNotFound(): void
    {
        $other = $this->factory()->create('entry-summary-other@example.com');

        $this->requestSummary($this->seedEntry($other));

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
    }

    public function testASecondRequestWhileOneRunsIsRefused(): void
    {
        $lockFactory = self::getContainer()->get(LockFactory::class);
        self::assertInstanceOf(LockFactory::class, $lockFactory);
        $heldLock = $lockFactory->createLock(
            sprintf('summary-%d-entry-%d', $this->user->requireId(), $this->entry->requireId()),
        );
        self::assertTrue($heldLock->acquire());

        try {
            $this->requestSummary($this->entry);
        } finally {
            $heldLock->release();
        }

        $this->assertRejected($this->client, Response::HTTP_CONFLICT);
        self::assertSame('summary_in_progress', $this->payload($this->client)['type']);
    }

    public function testAShortSourceIsAProblemBeforeTheStream(): void
    {
        $this->requestSummary($this->entry, self::words(199));

        $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('summary_source_too_short', $this->payload($this->client)['type']);
    }

    public function testAnUnknownSourceFailsValidation(): void
    {
        $this->client->request(
            'POST',
            self::path($this->entry),
            server: $this->headers(),
            content: json_encode(['text' => self::words(200), 'source' => 'feed'], \JSON_THROW_ON_ERROR),
        );

        $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('validation_error', $this->payload($this->client)['type']);
    }

    public function testAProviderFailureEndsTheStreamWithItsProblem(): void
    {
        $this->chat()->queueFailure(ProviderUnreachableException::answeredWithStatus(Response::HTTP_BAD_GATEWAY));

        $this->requestSummary($this->entry);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $error = ServerSentEvents::parseLast($this->body());
        self::assertSame('error', $error['event']);
        self::assertSame('ai_provider_rejected', $error['data']['type']);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $error['data']['status']);
        self::assertSame(0, $this->summaryRowCount());
    }

    public function testAProviderRateLimitEndsTheStreamWithABusyProblem(): void
    {
        $this->chat()->queueFailure(new RetryableProviderException(Response::HTTP_TOO_MANY_REQUESTS, 30));

        $this->requestSummary($this->entry);

        $error = ServerSentEvents::parseLast($this->body());
        self::assertSame('error', $error['event']);
        self::assertSame('ai_provider_busy', $error['data']['type']);
        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $error['data']['status']);
        self::assertSame(0, $this->summaryRowCount());
    }

    public function testARejectedRequestEndsTheStreamWithTheProvidersReason(): void
    {
        $this->chat()->queueFailure(
            new ProviderRejectedRequestException(Response::HTTP_BAD_REQUEST, 'Context length exceeded.'),
        );

        $this->requestSummary($this->entry);

        $error = ServerSentEvents::parseLast($this->body());
        self::assertSame('error', $error['event']);
        self::assertSame('ai_provider_rejected', $error['data']['type']);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $error['data']['status']);
        self::assertSame('Context length exceeded.', $error['data']['detail']);
    }

    public function testAnEmptyAnswerEndsTheStreamWithSummaryEmpty(): void
    {
        $this->chat()->queueContent(' ');

        $this->requestSummary($this->entry);

        self::assertSame(['error'], ServerSentEvents::parseNames($this->body()));
        $error = ServerSentEvents::parse($this->body())[0];
        self::assertSame('summary_empty', $error['data']['type']);
        self::assertSame(Response::HTTP_BAD_GATEWAY, $error['data']['status']);
    }

    public function testTheRequestPastTheHourlyLimitIsRefused(): void
    {
        $limiter = self::getContainer()->get('limiter.summary');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $limiter);
        $limiter->create('user-' . $this->user->requireId())->consume(self::SUMMARY_LIMIT);

        $this->requestSummary($this->entry);

        $this->assertRejected($this->client, Response::HTTP_TOO_MANY_REQUESTS);
        self::assertSame([], $this->chat()->calls());
    }

    private function requestSummary(Entry $entry, ?string $text = null): void
    {
        $this->client->request(
            'POST',
            self::path($entry),
            server: $this->headers(),
            content: json_encode(['text' => $text ?? self::words(200), 'source' => 'reader'], \JSON_THROW_ON_ERROR),
        );
    }

    private static function path(Entry $entry): string
    {
        return sprintf('/api/entries/%d/summary', $entry->requireId());
    }

    /** @return array{HTTP_AUTHORIZATION: string, CONTENT_TYPE: string} */
    private function headers(): array
    {
        return $this->jsonBearerFor($this->user);
    }

    private function body(): string
    {
        return (string) $this->client->getInternalResponse()->getContent();
    }

    private static function words(int $count): string
    {
        return implode(' ', array_fill(0, $count, 'word'));
    }

    private function seedEntry(User $user): Entry
    {
        $entityManager = $this->entityManager();
        $feed = new Feed('https://example.com/' . uniqid('feed-', true) . '.rss');
        $now = new \DateTimeImmutable('2026-12-12 09:00:00');
        $entry = new Entry($feed, uniqid('guid-', true), null, 'Title', $now, $now);
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, $now));
        $entityManager->persist($entry);
        $entityManager->flush();

        return $entry;
    }

    private function chat(): StubChatClient
    {
        $chat = self::getContainer()->get(StubChatClient::class);
        self::assertInstanceOf(StubChatClient::class, $chat);

        return $chat;
    }

    private function summaryRowCount(): int
    {
        return $this->rowCount('SELECT COUNT(*) FROM article_summary WHERE user_id = ?');
    }

    private function summaryRunCount(): int
    {
        return $this->rowCount('SELECT COUNT(*) FROM summary_run WHERE user_id = ?');
    }

    private function rowCount(string $query): int
    {
        $count = $this->entityManager()->getConnection()->fetchOne($query, [$this->user->requireId()]);
        self::assertIsNumeric($count);

        return (int) $count;
    }
}
