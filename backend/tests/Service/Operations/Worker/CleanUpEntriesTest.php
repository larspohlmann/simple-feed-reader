<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\SubscriptionDay;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Ingestion\Refresh\RefreshSweepLock;
use App\Service\Operations\Worker\CleanUpEntries;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsOrphanedFeeds;
use App\Tests\Support\SubscriptionHistoryFixtures;

final class CleanUpEntriesTest extends DbTestCase
{
    use SeedsOrphanedFeeds;
    use SubscriptionHistoryFixtures;

    public function testFiringWithNothingToCleanUpReportsNothingDue(): void
    {
        self::assertSame(RunVerdict::NothingDue, $this->task()->__invoke());
    }

    public function testFiringReclaimsAnOrphanedFeedAndReportsTheWork(): void
    {
        $orphanId = $this->orphanedFeedId();

        self::assertSame(RunVerdict::Worked, $this->task()->__invoke());

        self::assertFalse($this->isFeedStored($orphanId));
    }

    public function testFiringRecordsHistoryAndPrunesAnAncientEntry(): void
    {
        $subscription = $this->subscriptionOfNewUser('cleanup@example.com', '-3 days');
        $ancient = $this->ancientEntryAmongRecentOnes($subscription->getFeed());

        self::assertSame(RunVerdict::Worked, $this->task()->__invoke());

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Entry::class, $ancient->getId()));
        self::assertGreaterThan(0, $this->recordedDays($subscription));
    }

    public function testFiringWhileARefreshHoldsTheLockDoesNothing(): void
    {
        $orphanId = $this->orphanedFeedId();
        $keepalive = $this->sweepLock()->acquire(time());
        self::assertNotNull($keepalive);

        try {
            self::assertSame(RunVerdict::NothingDue, $this->task()->__invoke());
        } finally {
            $keepalive->release();
        }

        self::assertTrue($this->isFeedStored($orphanId));
    }

    /** Twenty recent fillers hold the feed above EntryPruner's floor, so the ancient entry is prunable. */
    private function ancientEntryAmongRecentOnes(Feed $feed): Entry
    {
        $recent = new \DateTimeImmutable('-1 day');
        for ($index = 0; $index < 20; ++$index) {
            $this->arrival($feed, 'filler-' . $index, $recent->format('Y-m-d H:i:s'))->setPublishedAt($recent);
        }

        $ancientDate = new \DateTimeImmutable('-200 days');
        $ancient = $this->arrival($feed, 'ancient', $ancientDate->format('Y-m-d H:i:s'));
        $ancient->setPublishedAt($ancientDate);
        $this->entityManager->flush();

        return $ancient;
    }

    private function recordedDays(Subscription $subscription): int
    {
        return $this->entityManager->getRepository(SubscriptionDay::class)
            ->count(['subscription' => $subscription->requireId()]);
    }

    private function sweepLock(): RefreshSweepLock
    {
        /** @var RefreshSweepLock $sweepLock */
        $sweepLock = self::getContainer()->get(RefreshSweepLock::class);

        return $sweepLock;
    }

    private function task(): CleanUpEntries
    {
        /** @var CleanUpEntries $task */
        $task = self::getContainer()->get(CleanUpEntries::class);

        return $task;
    }
}
