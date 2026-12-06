<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance\MaintenanceSweep;

use App\Repository\PlannerStatisticsRepository;
use App\Service\Operations\Maintenance\MaintenanceSweep\PlannerStatisticsTickSweep;
use App\Service\Operations\Maintenance\Model\PlannerStatisticsRefreshReportModel;
use App\Tests\DbTestCase;
use App\Tests\Support\RecordingLogger;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Psr\Log\LogLevel;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class PlannerStatisticsTickSweepTest extends DbTestCase
{
    private const int TICK_WINDOW_SECONDS = 150;

    private MockClock $clock;
    private ArrayAdapter $refreshedCache;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-06 12:00:00', 'UTC');
        $this->refreshedCache = new ArrayAdapter(clock: $this->clock);
        $this->logger = new RecordingLogger();
    }

    public function testADueTickRetakesStatisticsTakenWhileATableWasTiny(): void
    {
        $this->skipUnlessSqlite();
        $this->createProbeAnalyzedAtTwoRowsThenFilled();

        $report = $this->sweep($this->entityManager->getConnection())->run($this->tickDeadline());

        self::assertEquals(PlannerStatisticsRefreshReportModel::refreshed(), $report);
        self::assertSame(['102 15'], $this->readProbeStatistics());
    }

    public function testASecondTickTheSameDayLeavesTheStatisticsAlone(): void
    {
        $this->skipUnlessSqlite();
        $sweep = $this->sweep($this->entityManager->getConnection());
        $sweep->run($this->tickDeadline());
        $this->createProbeAnalyzedAtTwoRowsThenFilled();
        $this->clock->modify('+23 hours');

        $report = $sweep->run($this->tickDeadline());

        self::assertEquals(PlannerStatisticsRefreshReportModel::none(), $report);
        self::assertSame(['2 1'], $this->readProbeStatistics());
    }

    public function testTheNextDaysTickRefreshesAgain(): void
    {
        $this->skipUnlessSqlite();
        $sweep = $this->sweep($this->entityManager->getConnection());
        $sweep->run($this->tickDeadline());
        $this->clock->modify('+1 day +1 second');

        self::assertEquals(PlannerStatisticsRefreshReportModel::refreshed(), $sweep->run($this->tickDeadline()));
    }

    public function testATickWithoutTimeLeftLeavesTheRefreshForTheNextTick(): void
    {
        $this->skipUnlessSqlite();
        $sweep = $this->sweep($this->entityManager->getConnection());

        $tooLate = $sweep->run($this->clock->now()->modify('+4 seconds'));

        self::assertEquals(PlannerStatisticsRefreshReportModel::none(), $tooLate);
        self::assertEquals(PlannerStatisticsRefreshReportModel::refreshed(), $sweep->run($this->tickDeadline()));
    }

    public function testATickWithExactlyTheBudgetLeftRefreshes(): void
    {
        $this->skipUnlessSqlite();
        $sweep = $this->sweep($this->entityManager->getConnection());

        $report = $sweep->run($this->clock->now()->modify('+5 seconds'));

        self::assertEquals(PlannerStatisticsRefreshReportModel::refreshed(), $report);
    }

    public function testALockedDatabaseIsLoggedReportedAndRetriedTheNextDay(): void
    {
        $sweep = $this->sweep($this->lockedSqliteConnection());

        $failed = $sweep->run($this->tickDeadline());
        $sameDay = $sweep->run($this->tickDeadline());
        $this->clock->modify('+1 day +1 second');
        $nextDay = $sweep->run($this->tickDeadline());

        self::assertEquals(PlannerStatisticsRefreshReportModel::failed(), $failed);
        self::assertEquals(PlannerStatisticsRefreshReportModel::none(), $sameDay);
        self::assertEquals(PlannerStatisticsRefreshReportModel::failed(), $nextDay);
        self::assertSame([LogLevel::WARNING, LogLevel::WARNING], array_column($this->logger->records, 'level'));
        self::assertInstanceOf(
            LockWaitTimeoutException::class,
            $this->logger->records[0]['context']['exception'] ?? null,
        );
    }

    public function testOnMySqlTheTickReportsNothingAndMarksNoDay(): void
    {
        $mySqlConnection = $this->createStub(Connection::class);
        $mySqlConnection->method('getDatabasePlatform')->willReturn(new MySQL84Platform());

        $report = $this->sweep($mySqlConnection)->run($this->tickDeadline());

        self::assertEquals(PlannerStatisticsRefreshReportModel::none(), $report);
        self::assertSame([], $this->refreshedCache->getValues());
    }

    private function sweep(Connection $connection): PlannerStatisticsTickSweep
    {
        return new PlannerStatisticsTickSweep(
            new PlannerStatisticsRepository($connection),
            $this->refreshedCache,
            $this->clock,
            $this->logger,
        );
    }

    private function lockedSqliteConnection(): Connection
    {
        $lockedConnection = $this->createStub(Connection::class);
        $lockedConnection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $lockedConnection->method('executeStatement')->willThrowException(
            $this->createStub(LockWaitTimeoutException::class),
        );

        return $lockedConnection;
    }

    private function tickDeadline(): \DateTimeImmutable
    {
        return $this->clock->now()->modify(\sprintf('+%d seconds', self::TICK_WINDOW_SECONDS));
    }

    private function createProbeAnalyzedAtTwoRowsThenFilled(): void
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
    }

    /** @return list<mixed> */
    private function readProbeStatistics(): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT stat FROM sqlite_stat1 WHERE tbl = 'planner_probe' AND idx = 'idx_planner_probe_feed'",
        );
    }
}
