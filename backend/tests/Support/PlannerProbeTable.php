<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

/** An indexed SQLite table whose planner statistics a test can read back, for the statistics refresh paths. */
final class PlannerProbeTable
{
    private function __construct()
    {
    }

    public static function create(Connection $connection): void
    {
        $connection->executeStatement('CREATE TABLE planner_probe (id INTEGER PRIMARY KEY, feed INTEGER NOT NULL)');
        $connection->executeStatement('CREATE INDEX idx_planner_probe_feed ON planner_probe (feed)');
    }

    public static function fill(Connection $connection): void
    {
        $connection->executeStatement(
            'WITH RECURSIVE counter(value) AS (SELECT 1 UNION ALL SELECT value + 1 FROM counter WHERE value < 100)'
            . ' INSERT INTO planner_probe (feed) SELECT value % 7 FROM counter',
        );
    }

    /** Statistics taken at two rows ("2 1") under a table that then holds 102. */
    public static function createAnalyzedAtTwoRowsThenFilled(Connection $connection): void
    {
        self::create($connection);
        $connection->executeStatement('INSERT INTO planner_probe (feed) VALUES (1), (2)');
        $connection->executeStatement('ANALYZE planner_probe');
        self::fill($connection);
    }

    /** @return list<mixed> the index's sqlite_stat1 `stat` values */
    public static function readStatistics(Connection $connection): array
    {
        return $connection->fetchFirstColumn(
            "SELECT stat FROM sqlite_stat1 WHERE tbl = 'planner_probe' AND idx = 'idx_planner_probe_feed'",
        );
    }
}
