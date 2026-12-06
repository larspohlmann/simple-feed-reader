<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\Model;

/** Whether this tick refreshed SQLite's planner statistics, and whether the attempt failed. */
final readonly class PlannerStatisticsRefreshReportModel
{
    private function __construct(
        public bool $refreshed,
        public bool $failed,
    ) {
    }

    public static function none(): self
    {
        return new self(false, false);
    }

    public static function refreshed(): self
    {
        return new self(true, false);
    }

    public static function failed(): self
    {
        return new self(false, true);
    }
}
