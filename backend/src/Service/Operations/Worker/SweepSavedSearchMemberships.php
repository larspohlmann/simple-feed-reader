<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use App\Service\Library\Search\Membership\Model\SweepBudgetModel;
use App\Service\Library\Search\Membership\SavedSearchMembershipSweep;
use Psr\Log\LoggerInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask(frequency: '1 minute', schedule: 'worker')]
final readonly class SweepSavedSearchMemberships
{
    /** The worker has no FastCGI window to fit; one firing may walk a whole backfill. */
    private const int BUDGET_SECONDS = 60;

    public function __construct(
        private SavedSearchMembershipSweep $sweep,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): VerdictReportInterface
    {
        $report = $this->sweep->sweep(SweepBudgetModel::seconds(self::BUDGET_SECONDS));
        $this->logger->info('Worker saved-search membership sweep finished.', ['report' => $report->toLogContext()]);

        return $report;
    }
}
