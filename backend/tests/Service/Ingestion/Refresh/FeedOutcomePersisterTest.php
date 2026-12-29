<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh;

use App\Entity\Entry;
use App\Entity\EntryCategory;
use App\Entity\EntryGuid;
use App\Entity\Feed;
use App\Entity\LinkCard;
use App\Entity\ShareEnrichment;
use App\Enum\FeedStatus;
use App\Enum\ShareEnrichmentKind;
use App\Enum\SocialNetwork;
use App\Service\Ingestion\Refresh\FeedOutcomePersister;
use App\Service\Ingestion\Refresh\Model\FeedOutcome;
use App\Service\Ingestion\Refresh\Model\FeedRefreshResultModel;
use App\Service\Outbound\Fetch\Exception\FeedGoneException;
use App\Service\Outbound\Fetch\Exception\FeedThrottledException;
use App\Service\Outbound\Fetch\Exception\FeedUnreachableException;
use App\Service\Outbound\Fetch\Model\FetchOutcomeModel;
use App\Service\Outbound\Fetch\Model\FetchResponseModel;
use App\Tests\DbTestCase;
use App\Tests\Support\DuplicateKeyViolation;
use App\Tests\Support\FeedOutcomePersisters;
use App\Tests\Support\FlushFailingEntityManager;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\ReloadsEntities;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Component\Clock\MockClock;

final class FeedOutcomePersisterTest extends DbTestCase
{
    use ReloadsEntities;

    private MockClock $clock;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-07-21 12:00:00', 'UTC');
        $this->logger = new RecordingLogger();
    }

    public function testAFetchedDocumentReportsTheEntriesItCreatedAndLogsNothing(): void
    {
        $feed = $this->feed('https://one.example.com/feed');

        $result = $this->persister($this->entityManager)->persist(
            $feed,
            FetchOutcomeModel::succeeded(
                FetchResponseModel::fetched($feed->getUrl(), false, $this->rss(), '"e1"', null),
            ),
            $this->clock->now(),
        );

        self::assertSame(FeedOutcome::Fetched, $result->outcome);
        self::assertSame(2, $result->entriesCreated);
        self::assertSame('"e1"', $feed->getEtag());
        self::assertSame([], $this->logger->records);
    }

    public function testAFetchedPostIsQueuedForItsCardsAndNoPageIsFetched(): void
    {
        $feed = $this->feed('https://mastodon.example/@someone.rss');

        $this->persister($this->entityManager)->persist(
            $feed,
            FetchOutcomeModel::succeeded(
                FetchResponseModel::fetched($feed->getUrl(), false, $this->postRss(), null, null),
            ),
            $this->clock->now(),
        );

        $post = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'post-1']);
        self::assertInstanceOf(Entry::class, $post);
        $queued = $this->entityManager->getRepository(ShareEnrichment::class)->findBy(['entry' => $post]);
        self::assertCount(1, $queued);
        self::assertSame(ShareEnrichmentKind::LinkCards, $queued[0]->getKind());
        self::assertStringContainsString(
            '<a href="https://example.com/story"',
            (string) $post->getText()->getContentHtml(),
        );
        self::assertSame([], $this->entityManager->getRepository(LinkCard::class)->findBy(['entry' => $post]));
    }

    public function testAFailedFirstRefreshThatBroughtANewCategoryIsRetriedInFull(): void
    {
        $feed = $this->feed('https://mastodon.example/@someone.rss');
        $body = $this->postRss('<category>Europe</category>');
        $fetched = FetchOutcomeModel::succeeded(FetchResponseModel::fetched($feed->getUrl(), false, $body, null, null));

        $failing = new FlushFailingEntityManager($this->entityManager, thrown: DuplicateKeyViolation::exception());
        $aborted = $this->persister($failing)->persist($feed, $fetched, $this->clock->now());
        self::assertSame(FeedOutcome::Aborted, $aborted->outcome);
        $this->entityManager->clear();

        $this->persister($this->entityManager)->persist($this->reload($feed), $fetched, $this->clock->now());

        $posts = $this->entityManager->getRepository(Entry::class)->findBy(['guid.value' => 'post-1']);
        self::assertCount(1, $posts);
        $queued = $this->entityManager->getRepository(ShareEnrichment::class)->findBy(['entry' => $posts[0]]);
        self::assertCount(1, $queued);
        self::assertSame(ShareEnrichmentKind::LinkCards, $queued[0]->getKind());
        self::assertCount(1, $this->entityManager->getRepository(EntryCategory::class)->findBy(['entry' => $posts[0]]));
    }

    public function testAThrottledFetchIsLoggedAtInfo(): void
    {
        $feed = $this->feed('https://one.example.com/feed');

        $result = $this->persister($this->entityManager)->persist(
            $feed,
            FetchOutcomeModel::failed(new FeedThrottledException('HTTP 429', 90)),
            $this->clock->now(),
        );

        self::assertSame(FeedOutcome::Throttled, $result->outcome);
        self::assertSame(0, $result->entriesCreated);
        $this->assertLoggedOnce('info', 'Feed rate limited: {url}', ['url' => $feed->getUrl()]);
    }

    public function testAWithheldFeedWaitsWithoutAFailure(): void
    {
        $feed = $this->feed('https://one.example.com/feed');
        $feed->recordSuccessfulFetch($this->clock->now()->modify('-1 hour'), 60);

        $result = $this->persister($this->entityManager)->persist(
            $feed,
            FetchOutcomeModel::withheld(),
            $this->clock->now(),
        );

        self::assertSame(FeedOutcome::Throttled, $result->outcome);
        $stored = $this->reload($feed);
        self::assertEquals($this->clock->now()->modify('+1 hour'), $stored->getNextFetchAt());
        self::assertSame(0, $stored->getConsecutiveFailures());
    }

    public function testAGoneFeedIsLoggedAsAWarning(): void
    {
        $feed = $this->feed('https://one.example.com/feed');
        $gone = new FeedGoneException('HTTP 410 Gone');

        $result = $this->persister($this->entityManager)->persist(
            $feed,
            FetchOutcomeModel::failed($gone),
            $this->clock->now(),
        );

        self::assertSame(FeedOutcome::Failed, $result->outcome);
        $this->assertLoggedOnce('warning', 'Feed gone: {url}', ['url' => $feed->getUrl(), 'exception' => $gone]);
        self::assertSame(FeedStatus::Gone, $this->reload($feed)->getStatus());
    }

    public function testAFailedFetchIsLoggedAsAWarning(): void
    {
        $feed = $this->feed('https://one.example.com/feed');
        $unreachable = new FeedUnreachableException('connection refused');

        $result = $this->persister($this->entityManager)
            ->persist($feed, FetchOutcomeModel::failed($unreachable), $this->clock->now());

        self::assertSame(FeedOutcome::Failed, $result->outcome);
        $this->assertLoggedOnce(
            'warning',
            'Feed refresh failed: {url}',
            ['url' => $feed->getUrl(), 'exception' => $unreachable],
        );
        self::assertSame('connection refused', $this->reload($feed)->getLastErrorMessage());
    }

    public function testANotModifiedFeedIsStoredAsASuccessThatBroughtNothingNew(): void
    {
        $feed = $this->feed('https://one.example.com/feed');

        $result = $this->persister($this->entityManager)->persist(
            $feed,
            FetchOutcomeModel::succeeded(FetchResponseModel::notModified($feed->getUrl(), false, null, null)),
            $this->clock->now(),
        );

        self::assertSame(FeedOutcome::NotModified, $result->outcome);
        $reloaded = $this->reload($feed);
        self::assertSame('2026-07-21 12:00:00', $reloaded->getLastSuccessfulFetchAt()?->format('Y-m-d H:i:s'));
        self::assertNull($reloaded->getLastNewEntryAt());
    }

    public function testAStoredDocumentWaitsUntilItsAnswerIsStale(): void
    {
        $feed = $this->feed('https://one.example.com/feed');

        $this->persister($this->entityManager)->persist(
            $feed,
            FetchOutcomeModel::succeeded(
                FetchResponseModel::fetched($feed->getUrl(), false, $this->rss(), null, null, 900),
            ),
            $this->clock->now(),
        );

        $reloaded = $this->reload($feed);
        self::assertSame('2026-07-21 12:15:00', $reloaded->getNextFetchAt()?->format('Y-m-d H:i:s'));
        self::assertSame(5, $reloaded->getFetchIntervalMinutes());
    }

    public function testAStoredDocumentsTtlBecomesItsInterval(): void
    {
        $feed = $this->feed('https://one.example.com/feed');
        $body = str_replace('<title>T</title>', '<title>T</title><ttl>60</ttl>', $this->rss());

        $this->persister($this->entityManager)->persist(
            $feed,
            FetchOutcomeModel::succeeded(FetchResponseModel::fetched($feed->getUrl(), false, $body, null, null)),
            $this->clock->now(),
        );

        self::assertSame(60, $this->reload($feed)->getFetchIntervalMinutes());
    }

    public function testANotModifiedFeedWaitsUntilItsAnswerIsStale(): void
    {
        $feed = $this->feed('https://one.example.com/feed');

        $this->persister($this->entityManager)->persist(
            $feed,
            FetchOutcomeModel::succeeded(FetchResponseModel::notModified($feed->getUrl(), false, null, null, 14400)),
            $this->clock->now(),
        );

        $reloaded = $this->reload($feed);
        self::assertSame('2026-07-21 16:00:00', $reloaded->getNextFetchAt()?->format('Y-m-d H:i:s'));
        self::assertSame(90, $reloaded->getFetchIntervalMinutes());
    }

    public function testAFailedFlushAbortsAndIsLoggedAsAnError(): void
    {
        $feed = $this->feed('https://one.example.com/feed');
        $duplicate = DuplicateKeyViolation::exception();
        $failingEntityManager = new FlushFailingEntityManager($this->entityManager, thrown: $duplicate);

        $result = $this->persister($failingEntityManager)->persist(
            $feed,
            FetchOutcomeModel::succeeded(FetchResponseModel::notModified($feed->getUrl(), false, null, null)),
            $this->clock->now(),
        );

        self::assertSame(FeedOutcome::Aborted, $result->outcome);
        $this->assertLoggedOnce(
            'error',
            'Refresh aborted: persistence failed for {url}',
            ['url' => $feed->getUrl(), 'exception' => $duplicate],
        );
    }

    public function testAFailedFlushInTheOrmAbortsToo(): void
    {
        $feed = $this->feed('https://one.example.com/feed');
        $staleLock = OptimisticLockException::lockFailed(Feed::class);
        $failingEntityManager = new FlushFailingEntityManager($this->entityManager, thrown: $staleLock);

        $result = $this->persister($failingEntityManager)->persist(
            $feed,
            FetchOutcomeModel::succeeded(FetchResponseModel::notModified($feed->getUrl(), false, null, null)),
            $this->clock->now(),
        );

        self::assertSame(FeedOutcome::Aborted, $result->outcome);
        $this->assertLoggedOnce(
            'error',
            'Refresh aborted: persistence failed for {url}',
            ['url' => $feed->getUrl(), 'exception' => $staleLock],
        );
    }

    public function testATemporaryRedirectLeavesTheFeedWhereItIs(): void
    {
        $feed = $this->feed('https://old.example.com/feed');

        $this->persister($this->entityManager)->persist(
            $feed,
            FetchOutcomeModel::succeeded(
                FetchResponseModel::notModified('https://new.example.com/feed', false, null, null),
            ),
            $this->clock->now(),
        );

        self::assertSame('https://old.example.com/feed', $feed->getUrl());
    }

    public function testAPermanentRedirectTargetOfExactlyTheColumnLengthIsAdopted(): void
    {
        $feed = $this->feed('https://old.example.com/feed');
        $target = 'https://new.example.com/' . str_repeat('p', 726);
        self::assertSame(750, mb_strlen($target));

        $this->persister($this->entityManager)->persist(
            $feed,
            FetchOutcomeModel::succeeded(FetchResponseModel::notModified($target, true, null, null)),
            $this->clock->now(),
        );

        self::assertSame($target, $feed->getUrl());
    }

    public function testAPermanentRedirectTargetIsMeasuredInCharactersNotBytes(): void
    {
        $feed = $this->feed('https://old.example.com/feed');
        $target = 'https://new.example.com/' . str_repeat('ü', 726);
        self::assertSame(750, mb_strlen($target));

        $this->persister($this->entityManager)->persist(
            $feed,
            FetchOutcomeModel::succeeded(FetchResponseModel::notModified($target, true, null, null)),
            $this->clock->now(),
        );

        self::assertSame($target, $feed->getUrl());
    }

    private function persister(EntityManagerInterface $entityManager): FeedOutcomePersister
    {
        return FeedOutcomePersisters::fromContainer(self::getContainer(), $this->entityManager, $this->clock)
            ->flushingThrough($entityManager)
            ->loggingTo($this->logger)
            ->idle();
    }

    public function testAPostDeletedFromTheReaderIsNotStoredAgain(): void
    {
        $feed = $this->feed('https://one.example.com/feed');
        $feed->classifyAs(SocialNetwork::Mastodon);

        $result = $this->persistWithOneTwoBuried($feed);

        self::assertSame(1, $result->entriesCreated);
        self::assertNull($this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'one-2']));
    }

    public function testAFeedOfNoNetworkHoldsNoPostSoItsTombstonesAreNotRead(): void
    {
        $result = $this->persistWithOneTwoBuried($this->feed('https://one.example.com/feed'));

        self::assertSame(2, $result->entriesCreated);
    }

    private function persistWithOneTwoBuried(Feed $feed): FeedRefreshResultModel
    {
        $persisters = FeedOutcomePersisters::fromContainer(self::getContainer(), $this->entityManager, $this->clock)
            ->loggingTo($this->logger);
        $persisters->tombstones()->bury($feed->requireId(), [EntryGuid::hashGuid('one-2')]);

        return $persisters->idle()->persist(
            $feed,
            FetchOutcomeModel::succeeded(FetchResponseModel::fetched($feed->getUrl(), false, $this->rss(), null, null)),
            $this->clock->now(),
        );
    }

    private function feed(string $url): Feed
    {
        $feed = new Feed($url);
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        return $feed;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function assertLoggedOnce(string $level, string $message, array $context): void
    {
        self::assertCount(1, $this->logger->records);
        self::assertSame($level, $this->logger->records[0]['level']);
        self::assertSame($message, $this->logger->records[0]['message']);
        self::assertSame($context, $this->logger->records[0]['context']);
    }

    private function rss(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>T</title>'
            . '<item><title>One</title><link>https://one.example.com/1</link><guid>one-1</guid></item>'
            . '<item><title>Two</title><link>https://one.example.com/2</link><guid>one-2</guid></item>'
            . '</channel></rss>';
    }

    private function postRss(string $category = ''): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>T</title>'
            . '<item><link>https://mastodon.example/@someone/1</link><guid>post-1</guid>' . $category
            . '<description>&lt;p&gt;Worth a read: https://example.com/story&lt;/p&gt;</description></item>'
            . '</channel></rss>';
    }
}
