<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use PHPUnit\Framework\TestCase;

final class PlannedTaskTest extends TestCase
{
    public function testOnlyThePurgeAndTheEntryCleanupHaveTheSchedulerAndOnlyTheTickHasTheTickAsSoleDriver(): void
    {
        $soleDrivers = [];
        foreach (PlannedTask::cases() as $task) {
            $soleDrivers[$task->value] = $task->soleDriver();
        }

        self::assertSame(
            [
                PlannedTask::FailedMessagePurge->value => PlannedTaskDriver::Scheduler,
                PlannedTask::EntryCleanup->value => PlannedTaskDriver::Scheduler,
                PlannedTask::MaintenanceTick->value => PlannedTaskDriver::Tick,
            ],
            array_filter($soleDrivers),
        );
    }

    public function testFrequenciesMatchThePlannedCadence(): void
    {
        self::assertSame(60, PlannedTask::Refresh->frequencySeconds());
        self::assertSame(10, PlannedTask::RecommendationRunsAdvance->frequencySeconds());
        self::assertSame(300, PlannedTask::EntryCleanup->frequencySeconds());
        self::assertSame(3600, PlannedTask::Digests->frequencySeconds());
        self::assertSame(3600, PlannedTask::SocialCachePrune->frequencySeconds());
        self::assertSame(86400, PlannedTask::PlannerStatistics->frequencySeconds());
        self::assertSame(86400, PlannedTask::DigestImagePrune->frequencySeconds());
        self::assertSame(0, PlannedTask::MaintenanceTick->frequencySeconds());
    }
}
