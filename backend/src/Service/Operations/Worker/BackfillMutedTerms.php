<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Library\Mute\MutedTermBackfill;
use App\Service\Library\Search\Membership\Model\SweepBudgetModel;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '1 minute', schedule: 'worker')]
final readonly class BackfillMutedTerms
{
    private const int BUDGET_SECONDS = 60;

    public function __construct(
        private MutedTermBackfill $backfill,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->backfill->sweep(
            SweepBudgetModel::seconds(self::BUDGET_SECONDS)->deadlineFrom($this->clock->now()),
        );
        $this->logger->info('Worker muted-term backfill finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
