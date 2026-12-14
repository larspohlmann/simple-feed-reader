<?php

declare(strict_types=1);

namespace App\Tests\Http\Admin;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Enum\PlannedTaskMissReason;
use App\Http\Admin\PlannedTasksJson;
use App\Repository\PlannedTaskRunRepository;
use App\Service\Operations\PlannedTask\Model\PlannedTaskEventModel;
use App\Service\Operations\PlannedTask\Model\PlannedTaskStatus;
use App\Service\Operations\PlannedTask\Model\PlannedTaskStatusModel;
use App\Tests\DbTestCase;

/** @phpstan-import-type TaskJson from PlannedTasksJson */
final class PlannedTasksJsonTest extends DbTestCase
{
    public function testAMissedRunKeepsEveryFieldAsAnExactValue(): void
    {
        $runs = $this->repository();
        $runs->saveStarted($this->event(PlannedTask::Refresh, '2026-12-14 10:00:00'));
        $runs->saveKeptUp($this->event(PlannedTask::Refresh, '2026-12-14 10:00:02'), 2000);
        $runs->saveStarted($this->event(PlannedTask::Refresh, '2026-12-14 10:05:00'));
        $runs->saveMiss($this->event(PlannedTask::Refresh, '2026-12-14 10:05:03'), PlannedTaskMissReason::NoTimeLeft);

        $task = $this->taskJson(PlannedTask::Refresh, PlannedTaskStatus::Late);

        self::assertSame('refresh', $task['task']);
        self::assertSame('late', $task['status']);
        self::assertSame(60, $task['expectedSeconds']);
        self::assertSame('scheduler', $task['driver']);
        self::assertSame('2026-12-14T10:05:00+00:00', $task['startedAt']);
        self::assertSame('2026-12-14T10:05:03+00:00', $task['finishedAt']);
        self::assertFalse($task['unfinished']);
        self::assertSame('2026-12-14T10:00:02+00:00', $task['keptUpAt']);
        self::assertSame(2000, $task['keptUpMillis']);
        self::assertSame('2026-12-14T10:05:03+00:00', $task['missedAt']);
        self::assertSame('no_time_left', $task['missReason']);
        self::assertSame(1, $task['missesSinceKeptUp']);
        self::assertNull($task['failedAt']);
        self::assertNull($task['failureMessage']);
        self::assertSame([], $task['backlogs']);
    }

    public function testAFailedRunKeepsItsFailureFields(): void
    {
        $runs = $this->repository();
        $runs->saveStarted($this->event(PlannedTask::Digests, '2026-12-14 11:00:00'));
        $runs->saveFailure($this->event(PlannedTask::Digests, '2026-12-14 11:00:01'), 'mail server down');

        $task = $this->taskJson(PlannedTask::Digests, PlannedTaskStatus::Failing);

        self::assertSame('failing', $task['status']);
        self::assertSame('2026-12-14T11:00:00+00:00', $task['startedAt']);
        self::assertSame('2026-12-14T11:00:01+00:00', $task['failedAt']);
        self::assertSame('mail server down', $task['failureMessage']);
        self::assertNull($task['keptUpAt']);
        self::assertNull($task['keptUpMillis']);
        self::assertNull($task['missedAt']);
        self::assertNull($task['missReason']);
    }

    public function testARunStartedAfterItsLastFinishIsUnfinished(): void
    {
        $runs = $this->repository();
        $runs->saveKeptUp($this->event(PlannedTask::Refresh, '2026-12-14 10:00:02'), 2000);
        $runs->saveStarted($this->event(PlannedTask::Refresh, '2026-12-14 10:05:00'));

        self::assertTrue($this->taskJson(PlannedTask::Refresh, PlannedTaskStatus::OnTime)['unfinished']);
    }

    public function testATaskThatNeverRanHasNoRunFieldsAndNoMisses(): void
    {
        $json = PlannedTasksJson::from([
            new PlannedTaskStatusModel(PlannedTask::Transcripts, null, 120, PlannedTaskStatus::Late, []),
        ]);

        $task = $json['tasks'][0];
        self::assertSame('transcripts', $task['task']);
        self::assertSame(120, $task['expectedSeconds']);
        self::assertNull($task['driver']);
        self::assertNull($task['startedAt']);
        self::assertNull($task['finishedAt']);
        self::assertFalse($task['unfinished']);
        self::assertNull($task['keptUpAt']);
        self::assertNull($task['keptUpMillis']);
        self::assertNull($task['missedAt']);
        self::assertNull($task['missReason']);
        self::assertSame(0, $task['missesSinceKeptUp']);
        self::assertNull($task['failedAt']);
        self::assertNull($task['failureMessage']);
    }

    /** @return array{task: string, status: string, expectedSeconds: int, driver: ?string, startedAt: ?string, finishedAt: ?string, unfinished: bool, keptUpAt: ?string, keptUpMillis: ?int, missedAt: ?string, missReason: ?string, missesSinceKeptUp: int, failedAt: ?string, failureMessage: ?string, backlogs: list<array{queue: string, waiting: int, oldestQueuedAt: ?string}>} */
    private function taskJson(PlannedTask $task, PlannedTaskStatus $status): array
    {
        $this->entityManager->clear();
        $run = $this->repository()->findAllByTask()[$task->value];

        return PlannedTasksJson::from([new PlannedTaskStatusModel($task, $run, 60, $status, [])])['tasks'][0];
    }

    private function event(PlannedTask $task, string $at): PlannedTaskEventModel
    {
        $moment = new \DateTimeImmutable($at, new \DateTimeZone('UTC'));

        return new PlannedTaskEventModel($task, PlannedTaskDriver::Scheduler, $moment);
    }

    private function repository(): PlannedTaskRunRepository
    {
        $repository = $this->entityManager->getRepository(PlannedTaskRun::class);
        self::assertInstanceOf(PlannedTaskRunRepository::class, $repository);

        return $repository;
    }
}
