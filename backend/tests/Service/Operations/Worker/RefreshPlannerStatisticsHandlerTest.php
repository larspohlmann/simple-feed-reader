<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Service\Operations\Worker\Handler\RefreshPlannerStatisticsHandler;
use App\Service\Operations\Worker\Message\RefreshPlannerStatistics;
use App\Tests\DbTestCase;
use Doctrine\DBAL\Connection;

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
        $connection->executeStatement('CREATE TABLE planner_probe (id INTEGER PRIMARY KEY, feed INTEGER NOT NULL)');
        $connection->executeStatement('CREATE INDEX idx_planner_probe_feed ON planner_probe (feed)');
        $connection->executeStatement('INSERT INTO planner_probe (feed) VALUES (1), (2)');
        $connection->executeStatement('ANALYZE planner_probe');
        $connection->executeStatement(
            'WITH RECURSIVE counter(value) AS (SELECT 1 UNION ALL SELECT value + 1 FROM counter WHERE value < 100)'
            . ' INSERT INTO planner_probe (feed) SELECT value % 7 FROM counter',
        );

        $this->handler()->__invoke(new RefreshPlannerStatistics());

        self::assertSame(['102 15'], $this->readProbeStatistics($connection));
    }

    /** @return list<mixed> */
    private function readProbeStatistics(Connection $connection): array
    {
        return $connection->fetchFirstColumn(
            "SELECT stat FROM sqlite_stat1 WHERE tbl = 'planner_probe' AND idx = 'idx_planner_probe_feed'",
        );
    }

    private function handler(): RefreshPlannerStatisticsHandler
    {
        $handler = self::getContainer()->get(RefreshPlannerStatisticsHandler::class);
        self::assertInstanceOf(RefreshPlannerStatisticsHandler::class, $handler);

        return $handler;
    }
}
