<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use App\Doctrine\SqliteConnectionSetupDriver;
use App\Tests\Support\RecordingLogger;
use Doctrine\DBAL\Cache\ArrayResult;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * Every SQLite this suite runs on is 3.46 or newer, where `PRAGMA optimize` already gathers what the fallback would,
 * so the fallback's decisions are pinned here on a scripted connection.
 */
final class SqliteConnectionSetupDriverTest extends TestCase
{
    private const string STATISTICS_TABLE_LOOKUP = "SELECT 1 FROM sqlite_master WHERE name = 'sqlite_stat1'";
    private const string STATISTICS_ROW_LOOKUP = 'SELECT 1 FROM sqlite_stat1 LIMIT 1';
    private const string OPTIMIZE = 'PRAGMA optimize = 0x10002';

    /** @var list<string> */
    private array $executed = [];

    /** @var array<string, list<list<mixed>>> */
    private array $answers = [];

    private ?\Throwable $failure = null;
    private string $failingStatement = '';
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        $this->answers = [
            'PRAGMA busy_timeout' => [[60000]],
            self::STATISTICS_TABLE_LOOKUP => [[1]],
            self::STATISTICS_ROW_LOOKUP => [[1]],
        ];
    }

    public function testFreshStatisticsAreLeftToOptimize(): void
    {
        $this->open();

        self::assertSame(
            [
                'PRAGMA foreign_keys = ON',
                'PRAGMA journal_mode = WAL',
                'PRAGMA analysis_limit = 400',
                'PRAGMA busy_timeout = 0',
                self::OPTIMIZE,
                'PRAGMA busy_timeout = 60000',
            ],
            $this->executed,
        );
    }

    public function testAMissingStatisticsTableIsAnalyzed(): void
    {
        $this->answers[self::STATISTICS_TABLE_LOOKUP] = [];
        $this->answers[self::STATISTICS_ROW_LOOKUP] = [];

        $this->open();

        self::assertContains('ANALYZE', $this->executed);
    }

    public function testAnEmptyStatisticsTableIsAnalyzed(): void
    {
        $this->answers[self::STATISTICS_ROW_LOOKUP] = [];

        $this->open();

        self::assertContains('ANALYZE', $this->executed);
    }

    public function testALockedDatabaseIsLoggedAndGetsItsBusyTimeoutBack(): void
    {
        $this->failingStatement = self::OPTIMIZE;
        $this->failure = PdoDriverException::new(new \PDOException('database is locked'));

        $this->open();

        self::assertSame([LogLevel::INFO], array_column($this->logger->records, 'level'));
        self::assertSame($this->failure, $this->logger->records[0]['context']['exception'] ?? null);
        self::assertSame('PRAGMA busy_timeout = 60000', array_last($this->executed));
    }

    public function testAnUnexpectedFailureStillGivesTheBusyTimeoutBack(): void
    {
        $this->failingStatement = self::OPTIMIZE;
        $this->failure = new \LogicException('not a driver failure');

        try {
            $this->open();
            self::fail('The unexpected failure must reach the caller.');
        } catch (\LogicException) {
            self::assertSame('PRAGMA busy_timeout = 60000', array_last($this->executed));
        }
    }

    private function open(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('exec')->willReturnCallback($this->recordStatement(...));
        $connection->method('query')->willReturnCallback(
            fn (string $sql): ArrayResult => new ArrayResult(['value'], $this->answers[$sql] ?? []),
        );
        $wrappedDriver = $this->createStub(Driver::class);
        $wrappedDriver->method('connect')->willReturn($connection);

        new SqliteConnectionSetupDriver($wrappedDriver, $this->logger)->connect(['driver' => 'pdo_sqlite']);
    }

    private function recordStatement(string $sql): int
    {
        $this->executed[] = $sql;
        if ($sql === $this->failingStatement && $this->failure !== null) {
            throw $this->failure;
        }

        return 0;
    }
}
