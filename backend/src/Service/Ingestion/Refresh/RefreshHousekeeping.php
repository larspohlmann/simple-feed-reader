<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh;

use App\Service\Ingestion\Feed\OrphanedFeedReclaimer;
use App\Service\Ingestion\Retention\EntryPruner;
use App\Service\Library\SubscriptionHistory\SubscriptionHistoryRecorder;
use Psr\Log\LoggerInterface;

/** The work only a pruning (maintenance) refresh or the worker's housekeeping does; a user refresh skips it. */
final readonly class RefreshHousekeeping
{
    public function __construct(
        private OrphanedFeedReclaimer $orphanedFeeds,
        private EntryPruner $pruner,
        private SubscriptionHistoryRecorder $history,
        private LoggerInterface $logger,
    ) {
    }

    public function reclaimOrphanedFeeds(): int
    {
        $reclaimed = $this->orphanedFeeds->reclaimAll();
        if ($reclaimed > 0) {
            $this->logger->info('Reclaimed orphaned feeds', ['count' => $reclaimed]);
        }

        return $reclaimed;
    }

    public function recordSubscriptionHistory(): int
    {
        $recorded = $this->history->recordCompletedDays();
        if ($recorded > 0) {
            $this->logger->info('Recorded subscription history days', ['count' => $recorded]);
        }

        return $recorded;
    }

    public function pruneEntries(): int
    {
        return $this->pruner->prune();
    }
}
