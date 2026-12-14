<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\PlannerStatisticsRepository;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class PlannerStatisticsInUse implements FeatureUseInterface
{
    public function __construct(private PlannerStatisticsRepository $plannerStatistics)
    {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::PlannerStatistics];
    }

    public function isInUse(): bool
    {
        return !$this->plannerStatistics->isKeptByTheDatabase();
    }
}
