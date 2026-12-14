<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\DatabasePlatform;
use App\Repository\PlannerStatisticsRepository;
use App\Service\Operations\Maintenance\FeatureUse\PlannerStatisticsInUse;
use App\Tests\DbTestCase;

final class PlannerStatisticsInUseTest extends DbTestCase
{
    public function testNamesThePlannerStatisticsTask(): void
    {
        self::assertSame([PlannedTask::PlannerStatistics], $this->check()->plannedTasks());
    }

    public function testPlannerStatisticsAreInUseExactlyWhereTheDatabaseDoesNotKeepThem(): void
    {
        self::assertSame(
            !DatabasePlatform::isMySql($this->entityManager->getConnection()),
            $this->check()->isInUse(),
        );
    }

    private function check(): PlannerStatisticsInUse
    {
        $statistics = self::getContainer()->get(PlannerStatisticsRepository::class);
        self::assertInstanceOf(PlannerStatisticsRepository::class, $statistics);

        return new PlannerStatisticsInUse($statistics);
    }
}
