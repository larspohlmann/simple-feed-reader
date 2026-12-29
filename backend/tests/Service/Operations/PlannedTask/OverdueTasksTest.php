<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\PlannedTask;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Operations\PlannedTask\Model\OverdueTasksModel;
use App\Service\Operations\PlannedTask\Model\StoppedDriverModel;
use App\Service\Operations\PlannedTask\OverdueTasks;
use App\Service\Operations\PlannedTask\PlannedTaskActivity;
use App\Service\Operations\PlannedTask\PlannedTaskExpectations;
use App\Tests\Support\BuildsPlannedTaskRuns;
use App\Tests\Support\StubPlannedTaskRuns;
use App\Tests\Support\UnusedFeatureUse;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class OverdueTasksTest extends TestCase
{
    use BuildsPlannedTaskRuns;

    /** @var array<string, PlannedTaskRun> */
    private array $runs = [];

    private ?UnusedFeatureUse $unusedFeature = null;

    public function testNothingRecordedIsNotOverdue(): void
    {
        self::assertSame(0, $this->countOverdue());
    }

    public function testARunAnHourAgoIsNotOverdue(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::Refresh, '-3600 seconds'));

        self::assertSame(0, $this->countOverdue());
    }

    public function testARunOverAnHourAgoIsOverdue(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::Refresh, '-3601 seconds'));

        self::assertSame(1, $this->countOverdue());
    }

    public function testAnHourlyTaskGetsTwoIntervals(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::Digests, '-7200 seconds'));

        self::assertSame(0, $this->countOverdue());

        $this->record($this->buildKeptUpRun(PlannedTask::Digests, '-7201 seconds'));

        self::assertSame(1, $this->countOverdue());
    }

    public function testADailyTaskGetsTwoIntervals(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::PlannerStatistics, '-172800 seconds'));

        self::assertSame(0, $this->countOverdue());

        $this->record($this->buildKeptUpRun(PlannedTask::PlannerStatistics, '-172801 seconds'));

        self::assertSame(1, $this->countOverdue());
    }

    public function testASingleFailureIsNotOverdue(): void
    {
        $this->record($this->buildFailingRun(PlannedTask::Refresh, '-600 seconds'));

        self::assertSame(0, $this->countOverdue());
    }

    public function testATaskFailingForOverAnHourIsOverdue(): void
    {
        $this->record($this->buildFailingRun(PlannedTask::Refresh, '-3601 seconds'));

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
        $this->record($this->buildKeptUpRun(PlannedTask::Trending, '-2 hours'));
        $this->unusedFeature = new UnusedFeatureUse(PlannedTask::Trending);

        self::assertSame(0, $this->countOverdue());
    }

    public function testFeaturesAreNotAskedWhileNothingIsOverdue(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::Trending, '-10 seconds'));
        $this->unusedFeature = new UnusedFeatureUse(PlannedTask::Trending);

        self::assertSame(0, $this->countOverdue());
        self::assertSame(0, $this->unusedFeature->questions);
    }

    public function testARetiredDriversOwnTaskIsNotCounted(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::EntryCleanup, '-25 hours', PlannedTaskDriver::Scheduler));
        $this->record($this->buildKeptUpRun(PlannedTask::Refresh, '-10 seconds'));

        self::assertSame(0, $this->countOverdue());
    }

    public function testATasksOwnDriverStillActiveIsCounted(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::EntryCleanup, '-2 hours', PlannedTaskDriver::Scheduler));
        $this->record($this->buildKeptUpRun(PlannedTask::Refresh, '-10 seconds', PlannedTaskDriver::Scheduler));

        self::assertSame(1, $this->countOverdue());
    }

    public function testAStoppedTickMakesEveryTaskOverdue(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::Refresh, '-2 hours'));
        $this->record($this->buildKeptUpRun(PlannedTask::LinkCards, '-2 hours'));
        $this->record($this->buildKeptUpRun(PlannedTask::Trending, '-2 hours'));
        $this->record($this->buildKeptUpRun(PlannedTask::MaintenanceTick, '-2 hours'));

        self::assertSame(4, $this->countOverdue());
    }

    public function testATickOnlyTaskIsNotCountedOnceTheWorkerRunsTheOthers(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::MaintenanceTick, '-2 hours'));
        $this->record($this->buildKeptUpRun(PlannedTask::Refresh, '-10 seconds', PlannedTaskDriver::Scheduler));

        self::assertSame(0, $this->countOverdue());
    }

    public function testAWorkerOnlyTaskIsNotCountedOnceTheTickRunsTheOthers(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::EntryCleanup, '-2 hours', PlannedTaskDriver::Scheduler));
        $this->record($this->buildKeptUpRun(PlannedTask::Refresh, '-10 seconds'));

        self::assertSame(0, $this->countOverdue());
    }

    public function testALongOutageKeepsItsFullCount(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::Refresh, '-25 hours'));
        $this->record($this->buildKeptUpRun(PlannedTask::MaintenanceTick, '-25 hours'));

        self::assertSame(2, $this->countOverdue());
    }

    public function testTheOverdueTasksAreNamed(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::Refresh, '-2 hours'));
        $this->record($this->buildKeptUpRun(PlannedTask::LinkCards, '-10 seconds'));
        $this->record($this->buildKeptUpRun(PlannedTask::Trending, '-2 hours'));

        self::assertSame([PlannedTask::Refresh, PlannedTask::Trending], $this->findOverdue()->tasks);
    }

    public function testNothingRecordedHasNoStoppedDriver(): void
    {
        self::assertNull($this->findOverdue()->stopped);
    }

    public function testAnAttemptExactlyAnHourAgoIsNotStopped(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::Refresh, '-3600 seconds'));

        self::assertNull($this->findOverdue()->stopped);
    }

    public function testNoAttemptForOverAnHourIsStopped(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::Refresh, '-3601 seconds'));

        $stopped = $this->findOverdue()->stopped;

        self::assertInstanceOf(StoppedDriverModel::class, $stopped);
        self::assertSame(PlannedTaskDriver::Tick, $stopped->driver);
        self::assertEquals($this->at('-3601 seconds'), $stopped->since);
    }

    #[TestWith(['missedAt'])]
    #[TestWith(['failedAt'])]
    #[TestWith(['startedAt'])]
    public function testARecentAttemptWithoutAGoodRunIsNotStopped(string $attempt): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::Refresh, '-2 hours'));
        $run = $this->buildKeptUpRun(PlannedTask::LinkCards, '-2 hours');
        $this->stamp($run, $attempt, '-10 seconds');
        $this->record($run);

        self::assertNull($this->findOverdue()->stopped);
    }

    public function testTheNewestAttemptsDriverIsTheStoppedOne(): void
    {
        $this->record($this->buildKeptUpRun(PlannedTask::Refresh, '-3 hours'));
        $this->record($this->buildKeptUpRun(PlannedTask::LinkCards, '-2 hours', PlannedTaskDriver::Scheduler));
        $this->record($this->buildKeptUpRun(PlannedTask::Trending, '-4 hours'));

        $stopped = $this->findOverdue()->stopped;

        self::assertInstanceOf(StoppedDriverModel::class, $stopped);
        self::assertSame(PlannedTaskDriver::Scheduler, $stopped->driver);
        self::assertEquals($this->at('-2 hours'), $stopped->since);
    }

    private function buildFailingRun(PlannedTask $task, string $lastGoodRunAgo): PlannedTaskRun
    {
        $run = $this->buildKeptUpRun($task, $lastGoodRunAgo);
        $this->stamp($run, 'startedAt', '-10 seconds');
        $this->stamp($run, 'failedAt', '-10 seconds');

        return $run;
    }

    private function countOverdue(): int
    {
        return count($this->findOverdue()->tasks);
    }

    private function findOverdue(): OverdueTasksModel
    {
        $overdueTasks = new OverdueTasks(
            new StubPlannedTaskRuns($this->runs),
            new PlannedTaskExpectations(300),
            new PlannedTaskActivity($this->unusedFeature === null ? [] : [$this->unusedFeature]),
            new NaiveUtcClock(new MockClock(self::NOW, 'UTC')),
        );

        return $overdueTasks->findOverdue();
    }

    private function record(PlannedTaskRun $run): void
    {
        $this->runs[$run->getTask()->value] = $run;
    }

    private function defaultDriver(): PlannedTaskDriver
    {
        return PlannedTaskDriver::Tick;
    }
}
