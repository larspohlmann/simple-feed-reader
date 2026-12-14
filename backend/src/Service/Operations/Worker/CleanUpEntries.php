<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Ingestion\Refresh\RefreshHousekeeping;
use App\Service\Ingestion\Refresh\RefreshSweepLock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '5 minutes', schedule: 'worker')]
final readonly class CleanUpEntries
{
    public function __construct(
        private RefreshSweepLock $sweepLock,
        private RefreshHousekeeping $housekeeping,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $keepalive = $this->sweepLock->acquire($this->clock->now()->getTimestamp());
        if (null === $keepalive) {
            return RunVerdict::NothingDue;
        }

        try {
            return RunVerdict::fromWorkDone($this->housekeeping->run($keepalive)->total());
        } finally {
            $keepalive->release();
        }
    }
}
