<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Curation\YourStream\YourStreamSweep;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Library\Search\Membership\Model\SweepBudgetModel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '1 minute', schedule: 'worker')]
final readonly class SweepYourStream
{
    private const int BUDGET_SECONDS = 60;

    public function __construct(
        private YourStreamSweep $sweep,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->sweep->sweep(SweepBudgetModel::seconds(self::BUDGET_SECONDS));
        $this->logger->info('Worker Your stream sweep finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
