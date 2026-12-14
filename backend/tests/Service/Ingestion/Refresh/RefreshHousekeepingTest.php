<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh;

use App\Entity\Feed;
use App\Entity\Subscription;
use App\Repository\OrphanedFeedRepository;
use App\Repository\RetentionRepository;
use App\Service\Ingestion\Feed\OrphanedFeedReclaimer;
use App\Service\Ingestion\Refresh\RefreshHousekeeping;
use App\Service\Ingestion\Retention\EntryPruner;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\EntryIndexers;
use App\Tests\Support\PostEnrichers;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\SubscriptionHistoryFixtures;
use App\Tests\Support\ThreadChains;
use Symfony\Component\Clock\MockClock;

/** Pruning itself, and recording before it, are pinned by RefreshRunnerTest and CleanUpEntriesTest. */
final class RefreshHousekeepingTest extends DbTestCase
{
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
        $orphanId = $this->orphanedFeed();

        self::assertSame(1, $this->housekeeping()->reclaimOrphanedFeeds());

        $this->entityManager->clear();
        self::assertNull($this->entityManager->getRepository(Feed::class)->find($orphanId));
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

        self::assertSame(6, $this->housekeeping()->recordSubscriptionHistory());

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
        self::assertSame(0, $this->housekeeping()->recordSubscriptionHistory());

        self::assertSame([], $this->logger->records);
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
                CanonicalItems::readRepository($this->entityManager),
            ),
            $this->historyWiring(self::NOW)->recorder(),
            $this->logger,
        );
    }

    private function orphanedFeed(): int
    {
        $feed = new Feed('https://orphan.example.com/rss');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        return $feed->requireId();
    }
}
