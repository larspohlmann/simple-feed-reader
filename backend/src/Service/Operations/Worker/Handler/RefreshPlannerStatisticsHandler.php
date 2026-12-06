<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker\Handler;

use App\Repository\PlannerStatisticsRepository;
use App\Service\Operations\Worker\Message\RefreshPlannerStatistics;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Statistics gathered while the tables were tiny would otherwise mislead the planner as the install grows. */
#[AsMessageHandler]
final readonly class RefreshPlannerStatisticsHandler
{
    public function __construct(private PlannerStatisticsRepository $plannerStatistics)
    {
    }

    public function __invoke(RefreshPlannerStatistics $message): void
    {
        $this->plannerStatistics->refresh();
    }
}
