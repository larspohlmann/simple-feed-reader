<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker;

use App\Repository\PlannerStatisticsRepository;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/** Statistics gathered while the tables were tiny would otherwise mislead the planner as the install grows. */
#[AsPeriodicTask(frequency: '1 day', schedule: 'worker')]
final readonly class RefreshPlannerStatistics
{
    public function __construct(private PlannerStatisticsRepository $plannerStatistics)
    {
    }

    public function __invoke(): VerdictReportInterface
    {
        if ($this->plannerStatistics->isKeptByTheDatabase()) {
            return RunVerdict::NothingDue;
        }

        $this->plannerStatistics->refresh();

        return RunVerdict::Worked;
    }
}
