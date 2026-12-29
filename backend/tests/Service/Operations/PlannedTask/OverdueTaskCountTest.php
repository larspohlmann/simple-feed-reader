<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\PlannedTask;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Operations\PlannedTask\OverdueTaskCount;
use App\Service\Operations\PlannedTask\PlannedTaskActivity;
use App\Service\Operations\PlannedTask\PlannedTaskExpectations;
use App\Service\Operations\PlannedTask\PlannedTaskRuns\PlannedTaskRunsInterface;
use App\Tests\Support\UnusedFeatureUse;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class OverdueTaskCountTest extends TestCase
{
    private const string NOW = '2026-12-14 10:00:00';

    /** @var array<string, PlannedTaskRun> */
    private array $runs = [];

    private ?UnusedFeatureUse $unusedFeature = null;

    public function testNothingRecordedIsNotOverdue(): void
    {
        self::assertSame(0, $this->countOverdue());
    }

    public function testARunAnHourAgoIsNotOverdue(): void
    {
        $this->record($this->keptUp(PlannedTask::Refresh, '-3600 seconds'));

        self::assertSame(0, $this->countOverdue());
    }

    public function testARunOverAnHourAgoIsOverdue(): void
    {
        $this->record($this->keptUp(PlannedTask::Refresh, '-3601 seconds'));

        self::assertSame(1, $this->countOverdue());
    }

    public function testAnHourlyTaskGetsTwoIntervals(): void
    {
        $this->record($this->keptUp(PlannedTask::Digests, '-7200 seconds'));

        self::assertSame(0, $this->countOverdue());

        $this->record($this->keptUp(PlannedTask::Digests, '-7201 seconds'));

        self::assertSame(1, $this->countOverdue());
    }

    public function testADailyTaskGetsTwoIntervals(): void
    {
        $this->record($this->keptUp(PlannedTask::PlannerStatistics, '-172800 seconds'));

        self::assertSame(0, $this->countOverdue());

        $this->record($this->keptUp(PlannedTask::PlannerStatistics, '-172801 seconds'));

        self::assertSame(1, $this->countOverdue());
    }

    public function testASingleFailureIsNotOverdue(): void
    {
        $this->record($this->failedSince(PlannedTask::Refresh, '-600 seconds'));

        self::assertSame(0, $this->countOverdue());
    }

    public function testATaskFailingForOverAnHourIsOverdue(): void
    {
        $this->record($this->failedSince(PlannedTask::Refresh, '-3601 seconds'));

        self::assertSame(1, $this->countOverdue());
    }

    public function testATaskWithoutAGoodRunIsNotCounted(): void
    {
        $run = new PlannedTaskRun(PlannedTask::Refresh, PlannedTaskDriver::Tick);
        $this->stamp($run, 'startedAt', '-2 hours');
        $this->stamp($run, 'failedAt', '-2 hours');
        $this->record($run);

        self::assertSame(0, $this->countOverdue());
    }

    public function testAnUnusedFeatureIsNotCounted(): void
    {
        $this->record($this->keptUp(PlannedTask::Trending, '-2 hours'));
        $this->unusedFeature = new UnusedFeatureUse(PlannedTask::Trending);

        self::assertSame(0, $this->countOverdue());
    }

    public function testFeaturesAreNotAskedWhileNothingIsOverdue(): void
    {
        $this->record($this->keptUp(PlannedTask::Trending, '-10 seconds'));
        $this->unusedFeature = new UnusedFeatureUse(PlannedTask::Trending);

        self::assertSame(0, $this->countOverdue());
        self::assertSame(0, $this->unusedFeature->questions);
    }

    public function testARetiredDriversOwnTaskIsNotCounted(): void
    {
        $this->record($this->keptUp(PlannedTask::EntryCleanup, '-25 hours', PlannedTaskDriver::Scheduler));
        $this->record($this->keptUp(PlannedTask::Refresh, '-10 seconds'));

        self::assertSame(0, $this->countOverdue());
    }

    public function testATasksOwnDriverStillActiveIsCounted(): void
    {
        $this->record($this->keptUp(PlannedTask::EntryCleanup, '-2 hours', PlannedTaskDriver::Scheduler));
        $this->record($this->keptUp(PlannedTask::Refresh, '-10 seconds', PlannedTaskDriver::Scheduler));

        self::assertSame(1, $this->countOverdue());
    }

    public function testAStoppedTickMakesEveryTaskOverdue(): void
    {
        $this->record($this->keptUp(PlannedTask::Refresh, '-2 hours'));
        $this->record($this->keptUp(PlannedTask::LinkCards, '-2 hours'));
        $this->record($this->keptUp(PlannedTask::Trending, '-2 hours'));
        $this->record($this->keptUp(PlannedTask::MaintenanceTick, '-2 hours'));

        self::assertSame(4, $this->countOverdue());
    }

    public function testATickOnlyTaskIsNotCountedOnceTheWorkerRunsTheOthers(): void
    {
        $this->record($this->keptUp(PlannedTask::MaintenanceTick, '-2 hours'));
        $this->record($this->keptUp(PlannedTask::Refresh, '-10 seconds', PlannedTaskDriver::Scheduler));

        self::assertSame(0, $this->countOverdue());
    }

    public function testAWorkerOnlyTaskIsNotCountedOnceTheTickRunsTheOthers(): void
    {
        $this->record($this->keptUp(PlannedTask::EntryCleanup, '-2 hours', PlannedTaskDriver::Scheduler));
        $this->record($this->keptUp(PlannedTask::Refresh, '-10 seconds'));

        self::assertSame(0, $this->countOverdue());
    }

    public function testALongOutageKeepsItsFullCount(): void
    {
        $this->record($this->keptUp(PlannedTask::Refresh, '-25 hours'));
        $this->record($this->keptUp(PlannedTask::MaintenanceTick, '-25 hours'));

        self::assertSame(2, $this->countOverdue());
    }

    private function countOverdue(): int
    {
        $runs = $this->runs;
        $overdueTaskCount = new OverdueTaskCount(
            new class ($runs) implements PlannedTaskRunsInterface {
                /** @param array<string, PlannedTaskRun> $runs */
                public function __construct(private readonly array $runs)
                {
                }

                public function findAllByTask(): array
                {
                    return $this->runs;
                }
            },
            new PlannedTaskExpectations(300),
            new PlannedTaskActivity($this->unusedFeature === null ? [] : [$this->unusedFeature]),
            new NaiveUtcClock(new MockClock(self::NOW, 'UTC')),
        );

        return $overdueTaskCount->countOverdue();
    }

    private function record(PlannedTaskRun $run): void
    {
        $this->runs[$run->getTask()->value] = $run;
    }

    private function keptUp(
        PlannedTask $task,
        string $ago,
        PlannedTaskDriver $driver = PlannedTaskDriver::Tick,
    ): PlannedTaskRun {
        $run = new PlannedTaskRun($task, $driver);
        $this->stamp($run, 'startedAt', $ago);
        $this->stamp($run, 'finishedAt', $ago);
        $this->stamp($run, 'keptUpAt', $ago);

        return $run;
    }

    private function failedSince(PlannedTask $task, string $keptUpAgo): PlannedTaskRun
    {
        $run = $this->keptUp($task, $keptUpAgo);
        $this->stamp($run, 'startedAt', '-10 seconds');
        $this->stamp($run, 'failedAt', '-10 seconds');

        return $run;
    }

    private function stamp(PlannedTaskRun $run, string $field, string $ago): void
    {
        $now = new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC'));

        (new \ReflectionProperty(PlannedTaskRun::class, $field))->setValue($run, $now->modify($ago));
    }
}
