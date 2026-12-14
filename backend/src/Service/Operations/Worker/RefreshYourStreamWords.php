<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Curation\YourStream\YourStreamWordSweep;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Library\Search\Membership\Model\SweepBudgetModel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '5 minutes', schedule: 'worker')]
final readonly class RefreshYourStreamWords
{
    public function __construct(
        private YourStreamWordSweep $yourStreamWords,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->yourStreamWords->sweep(
            SweepBudgetModel::seconds(YourStreamWordSweep::UNHURRIED_BUDGET_SECONDS),
        );
        $this->logger->info('Worker your-stream words refresh finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
