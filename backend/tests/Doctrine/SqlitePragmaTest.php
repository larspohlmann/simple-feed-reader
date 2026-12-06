<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Tests\DbTestCase;
use Doctrine\DBAL\Driver\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The pragmas are read back from the connection the APPLICATION uses, not from
 * one this test builds: the middleware only matters if doctrine.yaml actually
 * wires it, and a driver-level unit test would pass either way.
 */
final class SqlitePragmaTest extends DbTestCase
{
    private const string FILL_TABLE = 'WITH RECURSIVE counter(value) AS'
        . ' (SELECT 1 UNION ALL SELECT value + 1 FROM counter WHERE value < 100)'
        . ' INSERT INTO item (feed) SELECT value % 7 FROM counter';

    private string $databaseFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessSqlite();
        $this->databaseFile = sys_get_temp_dir() . '/planner-statistics-' . bin2hex(random_bytes(6)) . '.db';
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->databaseFile . '*') ?: []);
        parent::tearDown();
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

    public function testStatisticsSampleABoundedNumberOfRowsPerIndex(): void
    {
        self::assertSame('400', $this->pragma('analysis_limit'));
    }

    public function testTheStatisticsRefreshGivesBackTheBusyTimeout(): void
    {
        self::assertSame('60000', $this->pragma('busy_timeout'));
    }

    public function testOpeningAConnectionGathersPlannerStatistics(): void
    {
        $database = $this->createIndexedTable();
        $this->fillTable($database);

        self::assertSame([['tbl' => 'item', 'idx' => 'idx_item_feed']], $this->readStatistics($this->open()));
    }

    public function testStatisticsTakenWhileTheTablesWereEmptyAreGatheredAgain(): void
    {
        $database = $this->createIndexedTable();
        $database->exec('ANALYZE');
        $this->fillTable($database);

        self::assertSame([['tbl' => 'item', 'idx' => 'idx_item_feed']], $this->readStatistics($this->open()));
    }

    /** @return iterable<string, array{string, int}> */
    public static function lockedDatabases(): iterable
    {
        yield 'optimize meets the lock' => [self::FILL_TABLE, 100];
        yield 'the fallback ANALYZE meets the lock' => ['ANALYZE', 0];
    }

    #[DataProvider('lockedDatabases')]
    public function testAWriterHoldingTheLockDoesNotFailTheOpen(string $preparation, int $rows): void
    {
        $database = $this->createIndexedTable();
        $database->exec($preparation);
        $database->exec('BEGIN IMMEDIATE');

        $start = hrtime(true);
        $connection = $this->open();
        $elapsedMilliseconds = (hrtime(true) - $start) / 1e6;

        self::assertSame($rows, $connection->query('SELECT COUNT(*) FROM item')->fetchOne());
        self::assertLessThan(1000, $elapsedMilliseconds);
        $database->exec('ROLLBACK');
    }

    private function createIndexedTable(): \PDO
    {
        $database = new \PDO('sqlite:' . $this->databaseFile);
        $database->exec('PRAGMA journal_mode = WAL');
        $database->exec('CREATE TABLE item (id INTEGER PRIMARY KEY, feed INTEGER NOT NULL)');
        $database->exec('CREATE INDEX idx_item_feed ON item (feed)');

        return $database;
    }

    private function fillTable(\PDO $database): void
    {
        $database->exec(self::FILL_TABLE);
    }

    private function open(): Connection
    {
        return $this->entityManager->getConnection()->getDriver()->connect([
            'driver' => 'pdo_sqlite',
            'path' => $this->databaseFile,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function readStatistics(Connection $connection): array
    {
        return $connection->query('SELECT tbl, idx FROM sqlite_stat1')->fetchAllAssociative();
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
