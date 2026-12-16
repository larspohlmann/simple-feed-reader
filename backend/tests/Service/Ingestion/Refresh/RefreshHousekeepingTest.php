<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh;

use App\Entity\Subscription;
use App\Repository\OrphanedFeedRepository;
use App\Repository\RetentionRepository;
use App\Service\Ingestion\Feed\OrphanedFeedReclaimer;
use App\Service\Ingestion\Refresh\Pass\SweepLockKeepalive;
use App\Service\Ingestion\Refresh\RefreshHousekeeping;
use App\Service\Ingestion\Retention\EntryPruner;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\EntryIndexers;
use App\Tests\Support\OpenedPages;
use App\Tests\Support\PostEnrichers;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\SeedsOrphanedFeeds;
use App\Tests\Support\SubscriptionHistoryFixtures;
use App\Tests\Support\ThreadChains;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** Pruning itself, and recording before it, are pinned by RefreshRunnerTest and CleanUpEntriesTest. */
final class RefreshHousekeepingTest extends DbTestCase
{
    use SeedsOrphanedFeeds;
    use SubscriptionHistoryFixtures;

    private const string NOW = '2026-07-21 12:00:00';

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new RecordingLogger();
    }

    public function testReclaimsOrphanedFeedsAndLogsHowMany(): void
    {
        $orphanId = $this->orphanedFeedId();

        self::assertSame(1, $this->housekeeping()->reclaimOrphanedFeeds());

        self::assertFalse($this->isFeedStored($orphanId));
        self::assertCount(1, $this->logger->records);
        self::assertSame('info', $this->logger->records[0]['level']);
        self::assertSame('Reclaimed orphaned feeds', $this->logger->records[0]['message']);
        self::assertSame(['count' => 1], $this->logger->records[0]['context']);
    }

    public function testNothingToReclaimLogsNothing(): void
    {
        self::assertSame(0, $this->housekeeping()->reclaimOrphanedFeeds());

        self::assertSame([], $this->logger->records);
    }

    public function testRecordsSubscriptionHistoryAndLogsHowMany(): void
    {
        $subscription = $this->subscriptionWithArrivals();

        $work = $this->housekeeping()->recordHistoryAndPrune($this->heldKeepalive());

        self::assertSame(6, $work->recorded);
        self::assertSame(0, $work->reclaimed);
        $subscriptionId = $subscription->requireId();
        $stored = $this->storedDays()->since([$subscriptionId], '2026-07-20');
        self::assertSame(3, $stored->findDayCount($subscriptionId, '2026-07-20')->arrived);
        self::assertCount(1, $this->logger->records);
        self::assertSame('info', $this->logger->records[0]['level']);
        self::assertSame('Recorded subscription history days', $this->logger->records[0]['message']);
        self::assertSame(['count' => 6], $this->logger->records[0]['context']);
    }

    public function testNothingToRecordLogsNothing(): void
    {
        self::assertSame(0, $this->housekeeping()->recordHistoryAndPrune($this->heldKeepalive())->recorded);

        self::assertSame([], $this->logger->records);
    }

    public function testWithoutTheLockNeitherRecordsNorPrunes(): void
    {
        $this->subscriptionWithArrivals();

        $work = $this->housekeeping()->recordHistoryAndPrune(SweepLockKeepalive::withoutLock());

        self::assertSame([0, 0, 0], [$work->reclaimed, $work->recorded, $work->pruned]);
        self::assertSame([], $this->logger->records);
    }

    public function testARunReclaimsThenRecordsAndReportsEachStep(): void
    {
        $orphanId = $this->orphanedFeedId();
        $this->subscriptionWithArrivals();

        $work = $this->housekeeping()->run($this->heldKeepalive());

        self::assertSame([1, 6, 0], [$work->reclaimed, $work->recorded, $work->pruned]);
        self::assertSame(7, $work->total());
        self::assertFalse($this->isFeedStored($orphanId));
    }

    private function subscriptionWithArrivals(): Subscription
    {
        $subscription = $this->subscriptionOfNewUser('history@example.com', '2026-07-15 00:00:00');
        for ($index = 0; $index < 3; ++$index) {
            $this->arrival($subscription->getFeed(), 'arrival-' . $index, '2026-07-20 10:00:00');
        }
        $this->entityManager->flush();

        return $subscription;
    }

    private function housekeeping(): RefreshHousekeeping
    {
        return new RefreshHousekeeping(
            new OrphanedFeedReclaimer(new OrphanedFeedRepository(
                $this->entityManager,
                ThreadChains::repository($this->entityManager),
            )),
            new EntryPruner(
                new RetentionRepository(
                    $this->entityManager,
                    ThreadChains::repository($this->entityManager),
                ),
                $this->retentionSettings(),
                new MockClock(self::NOW, 'UTC'),
                EntryIndexers::with(new RecordingSearchIndexWriter()),
                PostEnrichers::sharedLinks($this->entityManager),
                OpenedPages::repository($this->entityManager),
                CanonicalItems::readRepository($this->entityManager),
            ),
            $this->historyWiring(self::NOW)->recorder(),
            $this->logger,
        );
    }

    private function heldKeepalive(): SweepLockKeepalive
    {
        $lock = new LockFactory(new InMemoryStore())->createLock('housekeeping');
        self::assertTrue($lock->acquire());
        $clock = new MockClock(self::NOW, 'UTC');

        return SweepLockKeepalive::holding($lock, $clock, $clock->now()->getTimestamp(), $this->logger);
    }
}
