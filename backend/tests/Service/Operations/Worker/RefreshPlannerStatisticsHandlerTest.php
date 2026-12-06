<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Service\Operations\Worker\Handler\RefreshPlannerStatisticsHandler;
use App\Service\Operations\Worker\Message\RefreshPlannerStatistics;
use App\Tests\DbTestCase;
use App\Tests\Support\PlannerProbeTable;

final class RefreshPlannerStatisticsHandlerTest extends DbTestCase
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

        $this->handler()->__invoke(new RefreshPlannerStatistics());

        self::assertSame(['102 15'], PlannerProbeTable::readStatistics($connection));
    }

    private function handler(): RefreshPlannerStatisticsHandler
    {
        $handler = self::getContainer()->get(RefreshPlannerStatisticsHandler::class);
        self::assertInstanceOf(RefreshPlannerStatisticsHandler::class, $handler);

        return $handler;
    }
}
