<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Repository\PlannerStatisticsRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use PHPUnit\Framework\TestCase;

/** MySQL keeps its own statistics, and a bare ANALYZE is not even valid there. */
final class PlannerStatisticsRepositoryTest extends TestCase
{
    public function testOnMySqlTheRefreshRunsNothing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQL84Platform());
        $connection->expects($this->never())->method('executeStatement');

        new PlannerStatisticsRepository($connection)->refresh();
    }
}
