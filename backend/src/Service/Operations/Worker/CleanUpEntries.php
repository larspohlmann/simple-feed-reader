<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Ingestion\Refresh\RefreshHousekeeping;
use App\Service\Ingestion\Refresh\RefreshRunner\RefreshRunner;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** The pruning half of a maintenance refresh, split off so the every-minute worker refresh stays cheap (#2951). */
#[AsPeriodicTask(frequency: '5 minutes', schedule: 'worker')]
final readonly class CleanUpEntries
{
    private const float LOCK_TTL_SECONDS = 300.0;

    public function __construct(
        private RefreshHousekeeping $housekeeping,
        private LockFactory $lockFactory,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $lock = $this->lockFactory->createLock(RefreshRunner::LOCK_NAME, self::LOCK_TTL_SECONDS);
        if (!$lock->acquire()) {
            return RunVerdict::NothingDue;
        }

        try {
            // Before the prune: a day is recorded while every entry it counts still exists.
            return RunVerdict::fromWorkDone(
                $this->housekeeping->reclaimOrphanedFeeds()
                + $this->housekeeping->recordSubscriptionHistory()
                + $this->housekeeping->pruneEntries(),
            );
        } finally {
            $lock->release();
        }
    }
}
