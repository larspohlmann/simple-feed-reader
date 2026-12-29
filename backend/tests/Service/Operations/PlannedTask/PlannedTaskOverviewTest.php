<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\PlannedTask;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Operations\PlannedTask\Model\PlannedTaskStatus;
use App\Service\Operations\PlannedTask\Model\PlannedTaskStatusModel;
use App\Service\Operations\PlannedTask\PlannedTaskActivity;
use App\Service\Operations\PlannedTask\PlannedTaskBacklogs;
use App\Service\Operations\PlannedTask\PlannedTaskExpectations;
use App\Service\Operations\PlannedTask\PlannedTaskOverview;
use App\Service\Operations\PlannedTask\PlannedTaskRuns\PlannedTaskRunsInterface;
use App\Service\Operations\Queue\Model\QueueBacklogModel;
use App\Service\Operations\Queue\Model\QueueDepthModel;
use App\Service\Operations\Queue\Model\QueueName;
use App\Service\Operations\Queue\QueueDepthList\QueueDepthListInterface;
use App\Tests\Support\UnusedFeatureUse;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class PlannedTaskOverviewTest extends TestCase
{
    private const string NOW = '2026-12-14 10:00:00';

    /** @var array<string, PlannedTaskRun> */
    private array $runs = [];

    /** @var list<QueueDepthModel> */
    private array $depths = [];

    private ?UnusedFeatureUse $unusedFeature = null;

    public function testAnInactiveTaskIsHiddenEvenWithWaitingWork(): void
    {
        $this->runs[PlannedTask::Trending->value] = $this->keptUp(PlannedTask::Trending, '-10 seconds');
        $this->depths = [
            new QueueDepthModel(QueueName::TrendingBuilds, QueueBacklogModel::counted(4, $this->at('-601 seconds'))),
        ];
        $this->unusedFeature = new UnusedFeatureUse(PlannedTask::Trending);

        self::assertNotContains(PlannedTask::Trending, $this->listedTasks());
    }

    public function testAnActiveTaskStillShows(): void
    {
        $this->runs[PlannedTask::Trending->value] = $this->keptUp(PlannedTask::Trending, '-10 seconds');

        self::assertContains(PlannedTask::Trending, $this->listedTasks());
    }

    public function testListingAsksEachFeatureOnce(): void
    {
        $this->unusedFeature = new UnusedFeatureUse(PlannedTask::Trending, PlannedTask::Digests);

        $this->overview()->list();

        self::assertSame(1, $this->unusedFeature->questions);
    }

    public function testATaskComingBackIntoUseAfterIdleFiringsIsOnTimeDespiteAnOlderFailure(): void
    {
        $run = $this->keptUp(PlannedTask::Trending, '-10 seconds');
        $this->stamp($run, 'failedAt', '-3 hours');
        $this->runs[PlannedTask::Trending->value] = $run;

        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::Trending));
    }

    public function testARecentKeptUpRunIsOnTime(): void
    {
        $this->runs[PlannedTask::Trending->value] = $this->keptUp(PlannedTask::Trending, '-100 seconds');

        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::Trending));
    }

    public function testNoKeptUpRunInTwiceTheIntervalIsLate(): void
    {
        $this->runs[PlannedTask::Trending->value] = $this->keptUp(PlannedTask::Trending, '-601 seconds');

        self::assertSame(PlannedTaskStatus::Late, $this->statusOf(PlannedTask::Trending));
    }

    public function testANeverRunTaskIsNotLateBeforeAnythingWasRecorded(): void
    {
        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::Refresh));
        self::assertNull($this->modelOf(PlannedTask::Refresh)->run);
    }

    public function testADailyNeverRunTaskIsNotLateWhenRecordingBeganMinutesAgo(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->keptUp(PlannedTask::Refresh, '-10 minutes');

        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::PlannerStatistics));
    }

    public function testADailyNeverRunTaskIsLateWhenRecordingBeganDaysAgo(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->keptUp(PlannedTask::Refresh, '-3 days');

        self::assertSame(PlannedTaskStatus::Late, $this->statusOf(PlannedTask::PlannerStatistics));
    }

    public function testAMinutelyNeverRunTaskIsLateWhenRecordingBeganMinutesAgo(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->keptUp(PlannedTask::Refresh, '-10 minutes');

        self::assertSame(60, $this->modelOf(PlannedTask::Transcripts)->expectedSeconds);
        self::assertSame(PlannedTaskStatus::Late, $this->statusOf(PlannedTask::Transcripts));
    }

    public function testRecordingBeganAtTheEarliestStartOfAnyRow(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->keptUp(PlannedTask::Refresh, '-10 minutes');
        $this->runs[PlannedTask::Digests->value] = $this->keptUp(PlannedTask::Digests, '-3 days');
        $this->runs[PlannedTask::Trending->value] = $this->keptUp(PlannedTask::Trending, '-1 minute');

        self::assertSame(PlannedTaskStatus::Late, $this->statusOf(PlannedTask::PlannerStatistics));
    }

    public function testAFailedLastAttemptIsFailing(): void
    {
        $run = $this->keptUp(PlannedTask::Refresh, '-200 seconds');
        $this->stamp($run, 'startedAt', '-20 seconds');
        $this->stamp($run, 'failedAt', '-10 seconds');
        $this->runs[PlannedTask::Refresh->value] = $run;

        self::assertSame(PlannedTaskStatus::Failing, $this->statusOf(PlannedTask::Refresh));
    }

    public function testAFailureBeforeALaterKeptUpRunIsNotFailing(): void
    {
        $run = $this->keptUp(PlannedTask::Refresh, '-10 seconds');
        $this->stamp($run, 'failedAt', '-100 seconds');
        $this->runs[PlannedTask::Refresh->value] = $run;

        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::Refresh));
    }

    public function testAnOldBacklogIsPilingUp(): void
    {
        $this->runs[PlannedTask::Trending->value] = $this->keptUp(PlannedTask::Trending, '-10 seconds');
        $this->depths = [
            new QueueDepthModel(QueueName::TrendingBuilds, QueueBacklogModel::counted(4, $this->at('-601 seconds'))),
            new QueueDepthModel(QueueName::Transcripts, QueueBacklogModel::counted(9, $this->at('-5000 seconds'))),
        ];

        $model = $this->modelOf(PlannedTask::Trending);

        self::assertSame(PlannedTaskStatus::PilingUp, $model->status);
        self::assertSame(
            [QueueName::TrendingBuilds],
            array_map(static fn (QueueDepthModel $depth): QueueName => $depth->queue, $model->backlogs),
        );
    }

    public function testAnOldTranscriptIsPilingUp(): void
    {
        $this->runs[PlannedTask::Transcripts->value] = $this->keptUp(PlannedTask::Transcripts, '-10 seconds');
        $this->depths = [
            new QueueDepthModel(QueueName::Transcripts, QueueBacklogModel::counted(2, $this->at('-1 day'))),
        ];

        self::assertSame(PlannedTaskStatus::PilingUp, $this->statusOf(PlannedTask::Transcripts));
    }

    public function testAnOldWaitingEpubExportIsNotPilingUp(): void
    {
        $this->runs[PlannedTask::EpubExports->value] = $this->keptUp(PlannedTask::EpubExports, '-10 seconds');
        $this->depths = [
            new QueueDepthModel(QueueName::EpubExports, QueueBacklogModel::counted(1, $this->at('-1 day'))),
        ];

        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::EpubExports));
    }

    public function testAnOldFailedMessageIsNotPilingUp(): void
    {
        $this->runs[PlannedTask::FailedMessagePurge->value] = $this->keptUp(
            PlannedTask::FailedMessagePurge,
            '-1 hour',
        );
        $this->depths = [
            new QueueDepthModel(QueueName::FailedMessages, QueueBacklogModel::counted(3, $this->at('-29 days'))),
        ];

        $model = $this->modelOf(PlannedTask::FailedMessagePurge);

        self::assertSame(PlannedTaskStatus::OnTime, $model->status);
        self::assertSame(3, $model->backlogs[0]->backlog->waiting);
    }

    public function testAnOldActiveRunIsNotPilingUp(): void
    {
        $this->runs[PlannedTask::RecommendationRunsAdvance->value] = $this->keptUp(
            PlannedTask::RecommendationRunsAdvance,
            '-5 seconds',
        );
        $this->depths = [
            new QueueDepthModel(QueueName::RecommendationRuns, QueueBacklogModel::counted(1, $this->at('-1 hour'))),
            new QueueDepthModel(QueueName::ProfileRuns, QueueBacklogModel::counted(1, $this->at('-1 hour'))),
        ];

        $model = $this->modelOf(PlannedTask::RecommendationRunsAdvance);

        self::assertSame(PlannedTaskStatus::OnTime, $model->status);
        self::assertCount(2, $model->backlogs);
    }

    public function testOldEnrichmentsWaitingForTheirPostAreNotPilingUp(): void
    {
        $this->runs[PlannedTask::LinkCards->value] = $this->keptUp(PlannedTask::LinkCards, '-10 seconds');
        $this->depths = [
            new QueueDepthModel(QueueName::ShareEnrichmentAppView, QueueBacklogModel::counted(6, $this->at('-1 day'))),
            new QueueDepthModel(
                QueueName::ShareEnrichmentSelfThread,
                QueueBacklogModel::counted(2, $this->at('-1 day')),
            ),
        ];

        $model = $this->modelOf(PlannedTask::LinkCards);

        self::assertSame(PlannedTaskStatus::OnTime, $model->status);
        self::assertSame(6, $model->backlogs[0]->backlog->waiting);
    }

    public function testAnOldLinkCardIsPilingUp(): void
    {
        $this->runs[PlannedTask::LinkCards->value] = $this->keptUp(PlannedTask::LinkCards, '-10 seconds');
        $this->depths = [
            new QueueDepthModel(
                QueueName::ShareEnrichmentLinkCards,
                QueueBacklogModel::counted(1, $this->at('-1 day')),
            ),
        ];

        self::assertSame(PlannedTaskStatus::PilingUp, $this->statusOf(PlannedTask::LinkCards));
    }

    public function testAYoungBacklogIsOnTime(): void
    {
        $this->runs[PlannedTask::Trending->value] = $this->keptUp(PlannedTask::Trending, '-10 seconds');
        $this->depths = [
            new QueueDepthModel(QueueName::TrendingBuilds, QueueBacklogModel::counted(4, $this->at('-599 seconds'))),
        ];

        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::Trending));
    }

    public function testARunStartedAfterItsLastFinishIsNotOnTime(): void
    {
        $run = $this->keptUp(PlannedTask::Transcripts, '-130 seconds');
        $this->stamp($run, 'startedAt', '-361 seconds');
        $this->stamp($run, 'finishedAt', '-370 seconds');
        $this->runs[PlannedTask::Transcripts->value] = $run;

        self::assertSame(PlannedTaskStatus::Late, $this->statusOf(PlannedTask::Transcripts));
    }

    public function testARunStartedJustNowAfterItsLastFinishIsStillOnTime(): void
    {
        $run = $this->keptUp(PlannedTask::Transcripts, '-30 seconds');
        $this->stamp($run, 'startedAt', '-2 seconds');
        $this->stamp($run, 'finishedAt', '-30 seconds');
        $this->runs[PlannedTask::Transcripts->value] = $run;

        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::Transcripts));
    }

    public function testExpectedIntervalFollowsTheRowsOwnDriver(): void
    {
        $this->runs[PlannedTask::Transcripts->value] = $this->keptUp(
            PlannedTask::Transcripts,
            '-10 seconds',
            PlannedTaskDriver::Tick,
        );
        $this->runs[PlannedTask::LinkCards->value] = $this->keptUp(PlannedTask::LinkCards, '-10 seconds');

        self::assertSame(300, $this->modelOf(PlannedTask::Transcripts)->expectedSeconds);
        self::assertSame(60, $this->modelOf(PlannedTask::LinkCards)->expectedSeconds);
    }

    public function testANeverRunRowFollowsTheDriverOfTheNewestAttempt(): void
    {
        $this->runs[PlannedTask::LinkCards->value] = $this->keptUp(PlannedTask::LinkCards, '-10 seconds');

        self::assertSame(60, $this->modelOf(PlannedTask::Transcripts)->expectedSeconds);
    }

    public function testANeverRunRowWithoutAnyAttemptExpectsTheTickInterval(): void
    {
        self::assertSame(300, $this->modelOf(PlannedTask::Transcripts)->expectedSeconds);
    }

    public function testThePurgeTaskIsHiddenWithoutSchedulerRuns(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->keptUp(
            PlannedTask::Refresh,
            '-10 seconds',
            PlannedTaskDriver::Tick,
        );
        $this->runs[PlannedTask::Digests->value] = $this->keptUp(PlannedTask::Digests, '-25 hours');

        self::assertNotContains(PlannedTask::FailedMessagePurge, $this->listedTasks());
        self::assertNotContains(PlannedTask::EntryCleanup, $this->listedTasks());
    }

    public function testThePurgeTaskShowsWithARecentSchedulerRun(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->keptUp(PlannedTask::Refresh, '-10 seconds');

        self::assertContains(PlannedTask::FailedMessagePurge, $this->listedTasks());
    }

    public function testTheEntryCleanupShowsWithARecentSchedulerRun(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->keptUp(PlannedTask::Refresh, '-10 seconds');

        self::assertContains(PlannedTask::EntryCleanup, $this->listedTasks());
    }

    public function testTheTickRowIsHiddenWithoutTickRuns(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->keptUp(PlannedTask::Refresh, '-10 seconds');

        self::assertNotContains(PlannedTask::MaintenanceTick, $this->listedTasks());
    }

    public function testTheTickRowShowsWhenTheTickRanWithinADay(): void
    {
        $this->runs[PlannedTask::MaintenanceTick->value] = $this->keptUp(
            PlannedTask::MaintenanceTick,
            '-23 hours',
            PlannedTaskDriver::Tick,
        );

        self::assertContains(PlannedTask::MaintenanceTick, $this->listedTasks());
        self::assertSame(300, $this->modelOf(PlannedTask::MaintenanceTick)->expectedSeconds);
    }

    public function testRowsComeInPlannedTaskOrder(): void
    {
        $this->runs[PlannedTask::MaintenanceTick->value] = $this->keptUp(
            PlannedTask::MaintenanceTick,
            '-1 hour',
            PlannedTaskDriver::Tick,
        );

        $listed = $this->listedTasks();

        self::assertSame(
            array_values(array_filter(
                PlannedTask::cases(),
                static fn (PlannedTask $task): bool => $task->soleDriver() !== PlannedTaskDriver::Scheduler,
            )),
            $listed,
        );
    }

    public function testAFailureAtTheMomentOfTheLastStartIsFailing(): void
    {
        $run = $this->keptUp(PlannedTask::Refresh, '-200 seconds');
        $this->stamp($run, 'startedAt', '-10 seconds');
        $this->stamp($run, 'failedAt', '-10 seconds');
        $this->runs[PlannedTask::Refresh->value] = $run;

        self::assertSame(PlannedTaskStatus::Failing, $this->statusOf(PlannedTask::Refresh));
    }

    public function testAFailureWithoutAStartIsFailing(): void
    {
        $run = new PlannedTaskRun(PlannedTask::Refresh, PlannedTaskDriver::Scheduler);
        $this->stamp($run, 'failedAt', '-10 seconds');
        $this->runs[PlannedTask::Refresh->value] = $run;

        self::assertSame(PlannedTaskStatus::Failing, $this->statusOf(PlannedTask::Refresh));
    }

    public function testAMissAfterAFailureStaysFailing(): void
    {
        $run = $this->keptUp(PlannedTask::Refresh, '-200 seconds');
        $this->stamp($run, 'startedAt', '-310 seconds');
        $this->stamp($run, 'failedAt', '-300 seconds');
        $this->stamp($run, 'missedAt', '-100 seconds');
        $this->runs[PlannedTask::Refresh->value] = $run;

        self::assertSame(PlannedTaskStatus::Failing, $this->statusOf(PlannedTask::Refresh));
    }

    public function testAKeptUpRunExactlyTwiceTheIntervalAgoIsOnTime(): void
    {
        $this->runs[PlannedTask::Trending->value] = $this->keptUp(PlannedTask::Trending, '-600 seconds');

        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::Trending));
    }

    public function testASchedulerDrivenRefreshIsOnTimeAt359Seconds(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->keptUp(PlannedTask::Refresh, '-359 seconds');

        self::assertSame(60, $this->modelOf(PlannedTask::Refresh)->expectedSeconds);
        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::Refresh));
    }

    public function testASchedulerDrivenRefreshIsLateAt361Seconds(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->keptUp(PlannedTask::Refresh, '-361 seconds');

        self::assertSame(PlannedTaskStatus::Late, $this->statusOf(PlannedTask::Refresh));
    }

    public function testATickDrivenRefreshKeepsTheTickInterval(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->keptUp(
            PlannedTask::Refresh,
            '-361 seconds',
            PlannedTaskDriver::Tick,
        );

        self::assertSame(300, $this->modelOf(PlannedTask::Refresh)->expectedSeconds);
        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::Refresh));
    }

    public function testAShortTaskGetsFiveMinutesOfSlackBeforeItIsLate(): void
    {
        $this->runs[PlannedTask::RecommendationRunsAdvance->value] = $this->keptUp(
            PlannedTask::RecommendationRunsAdvance,
            '-310 seconds',
        );

        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::RecommendationRunsAdvance));
    }

    public function testAShortTaskPastItsSlackIsLate(): void
    {
        $this->runs[PlannedTask::RecommendationRunsAdvance->value] = $this->keptUp(
            PlannedTask::RecommendationRunsAdvance,
            '-311 seconds',
        );

        self::assertSame(PlannedTaskStatus::Late, $this->statusOf(PlannedTask::RecommendationRunsAdvance));
    }

    public function testAnUnfinishedRunExactlyAtTheLateLimitIsOnTime(): void
    {
        $run = $this->keptUp(PlannedTask::Transcripts, '-100 seconds');
        $this->stamp($run, 'startedAt', '-360 seconds');
        $this->stamp($run, 'finishedAt', null);
        $this->runs[PlannedTask::Transcripts->value] = $run;

        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::Transcripts));
    }

    public function testAShortTasksBacklogGetsTheSameSlack(): void
    {
        $this->runs[PlannedTask::Transcripts->value] = $this->keptUp(PlannedTask::Transcripts, '-10 seconds');
        $this->depths = [
            new QueueDepthModel(QueueName::Transcripts, QueueBacklogModel::counted(2, $this->at('-360 seconds'))),
        ];

        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::Transcripts));
    }

    public function testABacklogExactlyTwiceTheIntervalOldIsOnTime(): void
    {
        $this->runs[PlannedTask::Trending->value] = $this->keptUp(PlannedTask::Trending, '-10 seconds');
        $this->depths = [
            new QueueDepthModel(QueueName::TrendingBuilds, QueueBacklogModel::counted(4, $this->at('-600 seconds'))),
        ];

        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::Trending));
    }

    public function testAnUnfinishedRunOlderThanTheLateLimitIsLate(): void
    {
        $run = $this->keptUp(PlannedTask::Transcripts, '-100 seconds');
        $this->stamp($run, 'startedAt', '-361 seconds');
        $this->stamp($run, 'finishedAt', null);
        $this->runs[PlannedTask::Transcripts->value] = $run;

        self::assertSame(PlannedTaskStatus::Late, $this->statusOf(PlannedTask::Transcripts));
    }

    public function testAnUnfinishedRunStartedJustNowIsOnTime(): void
    {
        $run = $this->keptUp(PlannedTask::Transcripts, '-100 seconds');
        $this->stamp($run, 'startedAt', '-2 seconds');
        $this->stamp($run, 'finishedAt', null);
        $this->runs[PlannedTask::Transcripts->value] = $run;

        self::assertSame(PlannedTaskStatus::OnTime, $this->statusOf(PlannedTask::Transcripts));
    }

    public function testAPurgeTaskWaitingWorkIsShownWithoutSchedulerRuns(): void
    {
        $this->depths = [new QueueDepthModel(QueueName::FailedMessages, QueueBacklogModel::counted(3, null))];

        self::assertContains(PlannedTask::FailedMessagePurge, $this->listedTasks());
    }

    public function testAPurgeTaskWithAnEmptyBacklogStaysHiddenWithoutSchedulerRuns(): void
    {
        $this->depths = [new QueueDepthModel(QueueName::FailedMessages, QueueBacklogModel::counted(0, null))];

        self::assertNotContains(PlannedTask::FailedMessagePurge, $this->listedTasks());
    }

    public function testAMissedOnlySchedulerRowKeepsThePurgeTaskVisible(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->attemptOnly(PlannedTask::Refresh, 'missedAt');

        self::assertContains(PlannedTask::FailedMessagePurge, $this->listedTasks());
    }

    public function testAFailedOnlySchedulerRowKeepsThePurgeTaskVisible(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->attemptOnly(PlannedTask::Refresh, 'failedAt');

        self::assertContains(PlannedTask::FailedMessagePurge, $this->listedTasks());
    }

    public function testAMissedOnlySchedulerRowDrivesANeverRunRowsInterval(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->attemptOnly(PlannedTask::Refresh, 'missedAt');

        self::assertSame(60, $this->modelOf(PlannedTask::Transcripts)->expectedSeconds);
    }

    public function testAFailedOnlySchedulerRowDrivesANeverRunRowsInterval(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->attemptOnly(PlannedTask::Refresh, 'failedAt');

        self::assertSame(60, $this->modelOf(PlannedTask::Transcripts)->expectedSeconds);
    }

    public function testAnOlderSchedulerAttemptDoesNotBeatANewerTickAttempt(): void
    {
        $this->runs[PlannedTask::Refresh->value] = $this->keptUp(PlannedTask::Refresh, '-100 seconds');
        $this->runs[PlannedTask::Digests->value] = $this->keptUp(
            PlannedTask::Digests,
            '-10 seconds',
            PlannedTaskDriver::Tick,
        );

        self::assertSame(300, $this->modelOf(PlannedTask::Transcripts)->expectedSeconds);
    }

    private function attemptOnly(PlannedTask $task, string $field): PlannedTaskRun
    {
        $run = new PlannedTaskRun($task, PlannedTaskDriver::Scheduler);
        $this->stamp($run, $field, '-10 seconds');

        return $run;
    }

    /** @return list<PlannedTask> */
    private function listedTasks(): array
    {
        return array_map(
            static fn (PlannedTaskStatusModel $model): PlannedTask => $model->task,
            $this->overview()->list(),
        );
    }

    private function statusOf(PlannedTask $task): PlannedTaskStatus
    {
        return $this->modelOf($task)->status;
    }

    private function modelOf(PlannedTask $task): PlannedTaskStatusModel
    {
        foreach ($this->overview()->list() as $model) {
            if ($model->task === $task) {
                return $model;
            }
        }

        self::fail($task->value . ' is not listed');
    }

    private function keptUp(
        PlannedTask $task,
        string $ago,
        PlannedTaskDriver $driver = PlannedTaskDriver::Scheduler,
    ): PlannedTaskRun {
        $run = new PlannedTaskRun($task, $driver);
        $this->stamp($run, 'startedAt', $ago);
        $this->stamp($run, 'finishedAt', $ago);
        $this->stamp($run, 'keptUpAt', $ago);

        return $run;
    }

    private function stamp(PlannedTaskRun $run, string $field, ?string $ago): void
    {
        (new \ReflectionProperty(PlannedTaskRun::class, $field))->setValue(
            $run,
            $ago === null ? null : $this->at($ago),
        );
    }

    private function at(string $ago): \DateTimeImmutable
    {
        return (new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')))->modify($ago);
    }

    private function overview(): PlannedTaskOverview
    {
        $runs = $this->runs;
        $depths = $this->depths;

        return new PlannedTaskOverview(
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
            new class ($depths) implements QueueDepthListInterface {
                /** @param list<QueueDepthModel> $depths */
                public function __construct(private readonly array $depths)
                {
                }

                public function all(): array
                {
                    return $this->depths;
                }
            },
            new PlannedTaskBacklogs(),
            $this->activity(),
            new NaiveUtcClock(new MockClock(self::NOW, 'UTC')),
            new PlannedTaskExpectations(300),
        );
    }

    private function activity(): PlannedTaskActivity
    {
        return new PlannedTaskActivity($this->unusedFeature === null ? [] : [$this->unusedFeature]);
    }
}
