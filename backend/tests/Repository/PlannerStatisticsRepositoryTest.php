<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Repository\PlannerStatisticsRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlannerStatisticsRepositoryTest extends TestCase
{
    /** @return iterable<string, array{AbstractPlatform, list<string>}> */
    public static function platforms(): iterable
    {
        yield 'SQLite samples a bounded number of rows per index' => [
            new SQLitePlatform(),
            ['PRAGMA analysis_limit = 400', 'ANALYZE'],
        ];
        yield 'MySQL keeps its own, and a bare ANALYZE is not valid there' => [new MySQL84Platform(), []];
    }

    /** @param list<string> $expectedStatements */
    #[DataProvider('platforms')]
    public function testTheRefreshRunsWhatItsPlatformNeeds(AbstractPlatform $platform, array $expectedStatements): void
    {
        $executed = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql) use (&$executed): int {
                $executed[] = $sql;

                return 0;
            },
        );

        new PlannerStatisticsRepository($connection)->refresh();

        self::assertSame($expectedStatements, $executed);
    }
}
