<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Doctrine\SqliteConnectionSetupDriver;
use App\Tests\Support\RecordingLogger;
use Doctrine\DBAL\Cache\ArrayResult;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/** The open's statements, pinned on a scripted connection that answers the statistics-table lookup as told. */
final class SqliteConnectionSetupDriverTest extends TestCase
{
    private const string STATISTICS_TABLE_LOOKUP = "SELECT 1 FROM sqlite_master WHERE name = 'sqlite_stat1'";
    private const string FIRST_STATISTICS = 'ANALYZE';
    private const string RESTORED_BUSY_TIMEOUT = 'PRAGMA busy_timeout = 60000';

    /** @var list<string> */
    private array $executed = [];

    /** @var list<list<mixed>> */
    private array $statisticsTableRows = [];

    private ?\Throwable $analyzeFailure = null;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    /** @return iterable<string, array{list<list<mixed>>, list<string>}> */
    public static function statisticsTables(): iterable
    {
        yield 'a normal open runs no statistics work' => [
            [[1]],
            ['PRAGMA foreign_keys = ON', 'PRAGMA journal_mode = WAL'],
        ];
        yield 'the first open gathers them without waiting for a writer' => [
            [],
            [
                'PRAGMA foreign_keys = ON',
                'PRAGMA journal_mode = WAL',
                'PRAGMA busy_timeout = 0',
                'PRAGMA analysis_limit = 400',
                self::FIRST_STATISTICS,
                self::RESTORED_BUSY_TIMEOUT,
            ],
        ];
    }

    /**
     * @param list<list<mixed>> $statisticsTableRows
     * @param list<string>      $expectedStatements
     */
    #[DataProvider('statisticsTables')]
    public function testTheOpenGathersStatisticsOnlyWhenItHasNone(
        array $statisticsTableRows,
        array $expectedStatements,
    ): void {
        $this->statisticsTableRows = $statisticsTableRows;

        $this->open();

        self::assertSame($expectedStatements, $this->executed);
    }

    /** @return iterable<string, array{\Throwable, list<string>}> */
    public static function failedAnalyses(): iterable
    {
        yield 'a locked or read-only database is logged and the open goes on' => [
            PdoDriverException::new(new \PDOException('database is locked')),
            [LogLevel::INFO],
        ];
        yield 'any other failure reaches the caller' => [new \LogicException('not a driver failure'), []];
    }

    /** @param list<string> $expectedLogLevels */
    #[DataProvider('failedAnalyses')]
    public function testAFailedAnalyzeGivesTheBusyTimeoutBack(\Throwable $failure, array $expectedLogLevels): void
    {
        $this->analyzeFailure = $failure;

        try {
            $this->open();
        } catch (\LogicException) {
            self::assertInstanceOf(\LogicException::class, $failure);
        }

        self::assertSame(self::RESTORED_BUSY_TIMEOUT, array_last($this->executed));
        self::assertSame($expectedLogLevels, array_column($this->logger->records, 'level'));
        self::assertSame(
            array_fill(0, count($expectedLogLevels), $failure),
            array_map(
                static fn (array $record): mixed => $record['context']['exception'] ?? null,
                $this->logger->records,
            ),
        );
    }

    private function open(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('exec')->willReturnCallback($this->recordStatement(...));
        $connection->method('query')->willReturnCallback(
            fn (string $sql): ArrayResult => new ArrayResult(
                ['value'],
                $sql === self::STATISTICS_TABLE_LOOKUP ? $this->statisticsTableRows : [[60000]],
            ),
        );
        $wrappedDriver = $this->createStub(Driver::class);
        $wrappedDriver->method('connect')->willReturn($connection);

        new SqliteConnectionSetupDriver($wrappedDriver, $this->logger)->connect(['driver' => 'pdo_sqlite']);
    }

    private function recordStatement(string $sql): int
    {
        $this->executed[] = $sql;
        if ($sql === self::FIRST_STATISTICS && $this->analyzeFailure !== null) {
            throw $this->analyzeFailure;
        }

        return 0;
    }
}
