<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Tests\DbTestCase;
use App\Tests\Support\PlannerProbeTable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;

/**
 * The pragmas are read back from the connection the APPLICATION uses, not from
 * one this test builds: the middleware only matters if doctrine.yaml actually
 * wires it, and a driver-level unit test would pass either way.
 */
final class SqlitePragmaTest extends DbTestCase
{
    private string $databaseFile;

    protected function setUp(): void
    {
        $this->databaseFile = sys_get_temp_dir() . '/planner-statistics-' . bin2hex(random_bytes(6)) . '.db';
        parent::setUp();
        $this->skipUnlessSqlite();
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

    public function testTheFirstOpenOfADatabaseWithoutStatisticsGathersThem(): void
    {
        $fixture = $this->createFilledProbeDatabase();

        $this->open();

        self::assertSame(['100 15'], PlannerProbeTable::readStatistics($fixture));
    }

    public function testAWriterHoldingTheLockDoesNotFailOrStallTheOpen(): void
    {
        $fixture = $this->createFilledProbeDatabase();
        $fixture->executeStatement('BEGIN IMMEDIATE');

        $start = hrtime(true);
        $connection = $this->open();
        $elapsedMilliseconds = (hrtime(true) - $start) / 1e6;

        self::assertSame(100, $connection->query('SELECT COUNT(*) FROM planner_probe')->fetchOne());
        self::assertLessThan(1000, $elapsedMilliseconds);
        $fixture->executeStatement('ROLLBACK');
    }

    /**
     * A deferred transaction that reads and then writes fails at once, without waiting, when another connection
     * commits in between; the worker's heartbeat does every ten seconds (#2799).
     */
    public function testATransactionHoldsTheWriteLockFromItsStart(): void
    {
        $fixture = $this->createFilledProbeDatabase();
        $fixture->executeStatement('PRAGMA busy_timeout = 0');
        $connection = $this->open();

        $connection->beginTransaction();
        $connection->query('SELECT COUNT(*) FROM planner_probe')->fetchOne();
        try {
            $fixture->executeStatement('DELETE FROM planner_probe WHERE 0');
            self::fail('Another connection wrote while the transaction was open.');
        } catch (LockWaitTimeoutException) {
            $connection->exec('DELETE FROM planner_probe WHERE 0');
        } finally {
            $connection->rollBack();
        }
        self::assertSame(100, $fixture->fetchOne('SELECT COUNT(*) FROM planner_probe'));
    }

    /** Built outside the middleware, so the file has no statistics until the application opens it. */
    private function createFilledProbeDatabase(): Connection
    {
        $fixture = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->databaseFile]);
        $fixture->executeStatement('PRAGMA journal_mode = WAL');
        PlannerProbeTable::create($fixture);
        PlannerProbeTable::fill($fixture);

        return $fixture;
    }

    private function open(): DriverConnection
    {
        return $this->entityManager->getConnection()->getDriver()->connect([
            'driver' => 'pdo_sqlite',
            'path' => $this->databaseFile,
        ]);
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
