<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\PlannedTask;

use App\Enum\PlannedTask;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PlannedTaskActivityWiringTest extends KernelTestCase
{
    public function testEveryWiredFeatureNamesAtLeastOneTask(): void
    {
        $features = self::getContainer()->get('test.feature_uses');
        self::assertInstanceOf(\Traversable::class, $features);

        $alwaysRunning = [
            PlannedTask::Refresh,
            PlannedTask::EntryCleanup,
            PlannedTask::FailedMessagePurge,
            PlannedTask::MaintenanceTick,
        ];

        foreach ($features as $feature) {
            self::assertInstanceOf(FeatureUseInterface::class, $feature);
            self::assertNotEmpty($feature->plannedTasks(), $feature::class);
            foreach ($feature->plannedTasks() as $task) {
                self::assertNotContains($task, $alwaysRunning, $feature::class);
            }
        }
    }
}
