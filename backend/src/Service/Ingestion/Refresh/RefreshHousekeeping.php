<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh;

use App\Service\Ingestion\Feed\OrphanedFeedReclaimer;
use App\Service\Ingestion\Refresh\Model\HousekeepingWorkModel;
use App\Service\Ingestion\Refresh\Pass\SweepLockKeepalive;
use App\Service\Ingestion\Retention\EntryPruner;
use App\Service\Library\SubscriptionHistory\SubscriptionHistoryRecorder;
use Psr\Log\LoggerInterface;

/** What a pruning refresh does around its pass, and the worker's entry cleanup alone; a user refresh skips it. */
final readonly class RefreshHousekeeping
{
    public function __construct(
        private OrphanedFeedReclaimer $orphanedFeeds,
        private EntryPruner $pruner,
        private SubscriptionHistoryRecorder $history,
        private LoggerInterface $logger,
    ) {
    }

    public function run(SweepLockKeepalive $keepalive): HousekeepingWorkModel
    {
        $reclaimed = $this->reclaimOrphanedFeeds();

        return $this->recordHistoryAndPrune($keepalive)->withReclaimed($reclaimed);
    }

    public function reclaimOrphanedFeeds(): int
    {
        $reclaimed = $this->orphanedFeeds->reclaimAll();
        if ($reclaimed > 0) {
            $this->logger->info('Reclaimed orphaned feeds', ['count' => $reclaimed]);
        }

        return $reclaimed;
    }

    public function recordHistoryAndPrune(SweepLockKeepalive $keepalive): HousekeepingWorkModel
    {
        $keepalive->beat();
        if (!$keepalive->isHoldingTheLock()) {
            return new HousekeepingWorkModel(0, 0, 0);
        }

        // Before the prune: a day is recorded while every entry it counts still exists.
        $recorded = $this->recordSubscriptionHistory();
        $keepalive->beat();
        $pruned = $keepalive->isHoldingTheLock() ? $this->pruner->prune() : 0;

        return new HousekeepingWorkModel(0, $recorded, $pruned);
    }

    private function recordSubscriptionHistory(): int
    {
        $recorded = $this->history->recordCompletedDays();
        if ($recorded > 0) {
            $this->logger->info('Recorded subscription history days', ['count' => $recorded]);
        }

        return $recorded;
    }
}
