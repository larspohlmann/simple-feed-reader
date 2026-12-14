<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance\MaintenanceSweep;

use App\Repository\PlannerStatisticsRepository;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Maintenance\MaintenanceSweep\PlannerStatisticsTickSweep;
use App\Service\Operations\Maintenance\Model\PlannerStatisticsRefresh;
use App\Tests\DbTestCase;
use App\Tests\Support\PlannerProbeTable;
use App\Tests\Support\RecordingLogger;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $connection = $this->entityManager->getConnection();
        PlannerProbeTable::createAnalyzedAtTwoRowsThenFilled($connection);

        $report = $this->sweep($connection)->run($this->tickDeadline());

        self::assertSame(PlannerStatisticsRefresh::Refreshed, $report);
        self::assertSame(['102 15'], PlannerProbeTable::readStatistics($connection));
    }

    /** @return iterable<string, array{string, PlannerStatisticsRefresh}> */
    public static function laterTicks(): iterable
    {
        yield 'the same day' => ['+23 hours', PlannerStatisticsRefresh::Skipped];
        yield 'the next day' => ['+1 day +1 second', PlannerStatisticsRefresh::Refreshed];
    }

    #[DataProvider('laterTicks')]
    public function testOneRefreshADay(string $later, PlannerStatisticsRefresh $expected): void
    {
        $this->skipUnlessSqlite();
        $sweep = $this->sweep($this->entityManager->getConnection());
        $sweep->run($this->tickDeadline());
        $this->clock->modify($later);

        self::assertSame($expected, $sweep->run($this->tickDeadline()));
    }

    /** @return iterable<string, array{int, list<PlannerStatisticsRefresh>}> */
    public static function timeLeft(): iterable
    {
        yield 'less than the budget leaves the day open' => [
            4,
            [PlannerStatisticsRefresh::SkippedForTime, PlannerStatisticsRefresh::Refreshed],
        ];
        yield 'exactly the budget refreshes' => [
            5,
            [PlannerStatisticsRefresh::Refreshed, PlannerStatisticsRefresh::Skipped],
        ];
    }

    /** @param list<PlannerStatisticsRefresh> $thisTickThenAFullOne */
    #[DataProvider('timeLeft')]
    public function testTheRefreshStartsOnlyWithItsBudgetLeft(int $secondsLeft, array $thisTickThenAFullOne): void
    {
        $this->skipUnlessSqlite();
        $sweep = $this->sweep($this->entityManager->getConnection());

        $thisTick = $sweep->run($this->clock->now()->modify(\sprintf('+%d seconds', $secondsLeft)));
        $fullTick = $sweep->run($this->tickDeadline());

        self::assertSame($thisTickThenAFullOne, [$thisTick, $fullTick]);
    }

    public function testNoTimeToAnalyzeIsSkippedForTime(): void
    {
        $this->skipUnlessSqlite();
        $sweep = $this->sweep($this->entityManager->getConnection());

        $report = $sweep->run($this->clock->now());

        self::assertSame(PlannerStatisticsRefresh::SkippedForTime, $report);
        self::assertSame(RunVerdict::OutOfTime, $report->runVerdict());
    }

    /** @return iterable<string, array{PlannerStatisticsRefresh, RunVerdict}> */
    public static function verdicts(): iterable
    {
        yield 'refreshed' => [PlannerStatisticsRefresh::Refreshed, RunVerdict::Worked];
        yield 'skipped' => [PlannerStatisticsRefresh::Skipped, RunVerdict::NothingDue];
        yield 'skipped for time' => [PlannerStatisticsRefresh::SkippedForTime, RunVerdict::OutOfTime];
        yield 'failed' => [PlannerStatisticsRefresh::Failed, RunVerdict::Failed];
    }

    #[DataProvider('verdicts')]
    public function testEachRefreshHasItsRunVerdict(PlannerStatisticsRefresh $refresh, RunVerdict $expected): void
    {
        self::assertSame($expected, $refresh->runVerdict());
    }

    public function testALockedDatabaseIsLoggedReportedAndRetriedTheNextDay(): void
    {
        $sweep = $this->sweep($this->lockedSqliteConnection());

        $failed = $sweep->run($this->tickDeadline());
        $sameDay = $sweep->run($this->tickDeadline());
        $this->clock->modify('+1 day +1 second');
        $nextDay = $sweep->run($this->tickDeadline());

        self::assertSame(
            [PlannerStatisticsRefresh::Failed, PlannerStatisticsRefresh::Skipped, PlannerStatisticsRefresh::Failed],
            [$failed, $sameDay, $nextDay],
        );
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

        self::assertSame(PlannerStatisticsRefresh::Skipped, $report);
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
}
