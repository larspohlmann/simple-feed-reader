<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Worker\RefreshPlannerStatistics;
use App\Tests\DbTestCase;
use App\Tests\Support\PlannerProbeTable;

final class RefreshPlannerStatisticsTest extends DbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessSqlite();
    }

    public function testStatisticsTakenWhileATableWasTinyAreRetakenOnceRowsArrive(): void
    {
        $connection = $this->entityManager->getConnection();
        PlannerProbeTable::createAnalyzedAtTwoRowsThenFilled($connection);

        self::assertSame(RunVerdict::Worked, $this->task()->__invoke());

        self::assertSame(['102 15'], PlannerProbeTable::readStatistics($connection));
    }

    private function task(): RefreshPlannerStatistics
    {
        $task = self::getContainer()->get(RefreshPlannerStatistics::class);
        self::assertInstanceOf(RefreshPlannerStatistics::class, $task);

        return $task;
    }
}
