<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\Enum\PlannedTask;
use PHPUnit\Framework\TestCase;

final class PlannedTaskTest extends TestCase
{
    public function testOnlyThePurgeIsSchedulerOnlyAndOnlyTheTickIsTickOnly(): void
    {
        $schedulerOnly = array_filter(
            PlannedTask::cases(),
            static fn (PlannedTask $task): bool => $task->isSchedulerOnly(),
        );
        $tickOnly = array_filter(PlannedTask::cases(), static fn (PlannedTask $task): bool => $task->isTickOnly());

        self::assertSame([PlannedTask::FailedMessagePurge], array_values($schedulerOnly));
        self::assertSame([PlannedTask::MaintenanceTick], array_values($tickOnly));
    }

    public function testFrequenciesMatchThePlannedCadence(): void
    {
        self::assertSame(10, PlannedTask::RecommendationRunsAdvance->frequencySeconds());
        self::assertSame(3600, PlannedTask::Digests->frequencySeconds());
        self::assertSame(86400, PlannedTask::PlannerStatistics->frequencySeconds());
        self::assertSame(0, PlannedTask::MaintenanceTick->frequencySeconds());
    }
}
