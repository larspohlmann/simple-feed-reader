<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Tests\DbTestCase;

/**
 * The pragmas are read back from the connection the APPLICATION uses, not from
 * one this test builds: the middleware only matters if doctrine.yaml actually
 * wires it, and a driver-level unit test would pass either way.
 */
final class SqlitePragmaTest extends DbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessSqlite();
    }

    public function testForeignKeysAreEnforced(): void
    {
        self::assertSame('1', $this->pragma('foreign_keys'));
    }

    /**
     * Without this the whole database locks for the length of every write, and
     * a refresh sweep writes for as long as it takes to ingest every feed.
     */
    public function testTheDatabaseUsesWriteAheadLogging(): void
    {
        self::assertSame('wal', strtolower($this->pragma('journal_mode')));
    }

    public function testOpeningAConnectionGathersPlannerStatistics(): void
    {
        $databaseFile = sys_get_temp_dir() . '/planner-statistics-' . bin2hex(random_bytes(6)) . '.db';
        $this->buildIndexedTable($databaseFile);

        try {
            $connection = $this->entityManager->getConnection()->getDriver()->connect([
                'driver' => 'pdo_sqlite',
                'path' => $databaseFile,
            ]);
            $this->skipBeforeSqliteChecksEveryTable($connection->getServerVersion());

            self::assertSame(
                [['tbl' => 'item', 'idx' => 'idx_item_feed']],
                $connection->query('SELECT tbl, idx FROM sqlite_stat1')->fetchAllAssociative(),
            );
        } finally {
            array_map(unlink(...), glob($databaseFile . '*') ?: []);
        }
    }

    private function buildIndexedTable(string $databaseFile): void
    {
        $database = new \PDO('sqlite:' . $databaseFile);
        $database->exec('CREATE TABLE item (id INTEGER PRIMARY KEY, feed INTEGER NOT NULL)');
        $database->exec('CREATE INDEX idx_item_feed ON item (feed)');
        $database->exec(
            'WITH RECURSIVE counter(value) AS (SELECT 1 UNION ALL SELECT value + 1 FROM counter WHERE value < 100)'
            . ' INSERT INTO item (feed) SELECT value % 7 FROM counter',
        );
    }

    /** Before 3.46 `PRAGMA optimize` checks only the tables the connection has queried, none at open. */
    private function skipBeforeSqliteChecksEveryTable(string $sqliteVersion): void
    {
        if (version_compare($sqliteVersion, '3.46.0', '<')) {
            self::markTestSkipped(sprintf('SQLite %s analyzes no table at connection open.', $sqliteVersion));
        }
    }

    private function pragma(string $name): string
    {
        // The pragma FUNCTION, because a bare `PRAGMA x` returns no result set
        // through the query path.
        $value = $this->entityManager->getConnection()->fetchOne(sprintf('SELECT * FROM pragma_%s()', $name));
        self::assertIsScalar($value);

        return (string) $value;
    }
}
