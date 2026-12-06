<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\MaintenanceSweep;

use App\Service\Operations\Maintenance\DailyPlannerStatisticsRefresh;
use App\Service\Operations\Maintenance\Model\PlannerStatisticsRefreshReportModel;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'plannerStatistics', priority: 3)]
final readonly class PlannerStatisticsTickSweep implements MaintenanceSweepInterface
{
    public function __construct(private DailyPlannerStatisticsRefresh $dailyPlannerStatisticsRefresh)
    {
    }

    public function run(\DateTimeImmutable $deadline): PlannerStatisticsRefreshReportModel
    {
        return $this->dailyPlannerStatisticsRefresh->run($deadline);
    }

    public function idleReport(): PlannerStatisticsRefreshReportModel
    {
        return PlannerStatisticsRefreshReportModel::none();
    }
}
