<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance;

use App\Repository\PlannerStatisticsRepository;
use App\Service\Operations\Maintenance\DailyPlannerStatisticsRefresh;
use App\Service\Operations\Maintenance\Model\PlannerStatisticsRefreshReportModel;
use App\Tests\DbTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class DailyPlannerStatisticsRefreshTest extends DbTestCase
{
    private const int TICK_WINDOW_SECONDS = 150;

    private MockClock $clock;
    private ArrayAdapter $refreshedCache;

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessSqlite();
        $this->clock = new MockClock('2026-12-06 12:00:00', 'UTC');
        $this->refreshedCache = new ArrayAdapter(clock: $this->clock);
    }

    public function testADueTickRetakesStatisticsTakenWhileATableWasTiny(): void
    {
        $this->createProbeAnalyzedAtTwoRowsThenFilled();

        $report = $this->refresh($this->entityManager->getConnection())->run($this->tickDeadline());

        self::assertEquals(PlannerStatisticsRefreshReportModel::refreshed(), $report);
        self::assertSame(['102 15'], $this->readProbeStatistics());
    }

    public function testASecondTickTheSameDayLeavesTheStatisticsAlone(): void
    {
        $refresh = $this->refresh($this->entityManager->getConnection());
        $refresh->run($this->tickDeadline());
        $this->createProbeAnalyzedAtTwoRowsThenFilled();
        $this->clock->modify('+23 hours');

        $report = $refresh->run($this->tickDeadline());

        self::assertEquals(PlannerStatisticsRefreshReportModel::none(), $report);
        self::assertSame(['2 1'], $this->readProbeStatistics());
    }

    public function testTheNextDaysTickRefreshesAgain(): void
    {
        $refresh = $this->refresh($this->entityManager->getConnection());
        $refresh->run($this->tickDeadline());
        $this->clock->modify('+1 day +1 second');

        self::assertEquals(PlannerStatisticsRefreshReportModel::refreshed(), $refresh->run($this->tickDeadline()));
    }

    public function testATickWithoutTimeLeftLeavesTheRefreshForTheNextTick(): void
    {
        $refresh = $this->refresh($this->entityManager->getConnection());

        $tooLate = $refresh->run($this->clock->now()->modify('+4 seconds'));

        self::assertEquals(PlannerStatisticsRefreshReportModel::none(), $tooLate);
        self::assertEquals(PlannerStatisticsRefreshReportModel::refreshed(), $refresh->run($this->tickDeadline()));
    }

    public function testALockedDatabaseIsReportedAndRetriedTheNextDay(): void
    {
        $lockedConnection = $this->createStub(Connection::class);
        $lockedConnection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $lockedConnection->method('executeStatement')->willThrowException(
            $this->createStub(LockWaitTimeoutException::class),
        );
        $refresh = $this->refresh($lockedConnection);

        $failed = $refresh->run($this->tickDeadline());
        $sameDay = $refresh->run($this->tickDeadline());
        $this->clock->modify('+1 day +1 second');
        $nextDay = $refresh->run($this->tickDeadline());

        self::assertEquals(PlannerStatisticsRefreshReportModel::failed(), $failed);
        self::assertEquals(PlannerStatisticsRefreshReportModel::none(), $sameDay);
        self::assertEquals(PlannerStatisticsRefreshReportModel::failed(), $nextDay);
    }

    private function refresh(Connection $connection): DailyPlannerStatisticsRefresh
    {
        return new DailyPlannerStatisticsRefresh(
            new PlannerStatisticsRepository($connection),
            $this->refreshedCache,
            $this->clock,
        );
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
