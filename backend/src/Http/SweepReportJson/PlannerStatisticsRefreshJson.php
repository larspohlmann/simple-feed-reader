<?php

declare(strict_types=1);

namespace App\Http\SweepReportJson;

use App\Service\Operations\Maintenance\Model\PlannerStatisticsRefreshReportModel;

final readonly class PlannerStatisticsRefreshJson implements SweepReportJsonInterface
{
    /** @return array{refreshed: bool, failed: bool}|null */
    public function figures(object $report): ?array
    {
        if (!$report instanceof PlannerStatisticsRefreshReportModel) {
            return null;
        }

        return ['refreshed' => $report->refreshed, 'failed' => $report->failed];
    }
}
