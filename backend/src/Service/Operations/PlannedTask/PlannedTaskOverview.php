<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Operations\PlannedTask\Model\PlannedTaskStatus;
use App\Service\Operations\PlannedTask\Model\PlannedTaskStatusModel;
use App\Service\Operations\PlannedTask\PlannedTaskRuns\PlannedTaskRunsInterface;
use App\Service\Operations\Queue\Model\QueueDepthModel;
use App\Service\Operations\Queue\QueueDepthList\QueueDepthListInterface;

final readonly class PlannedTaskOverview
{
    private const string DRIVER_SILENCE = '-24 hours';
    private const int LATE_FACTOR = 2;
    private const int LATE_SLACK_SECONDS = 300;

    public function __construct(
        private PlannedTaskRunsInterface $runs,
        private QueueDepthListInterface $queueDepths,
        private PlannedTaskBacklogs $taskBacklogs,
        private PlannedTaskActivity $activity,
        private NaiveUtcClock $clock,
        private int $tickIntervalSeconds,
    ) {
    }

    /** @return list<PlannedTaskStatusModel> */
    public function list(): array
    {
        $runs = $this->runs->findAllByTask();
        $now = $this->clock->now();
        $depths = $this->queueDepths->all();
        $newestDriver = $this->findNewestDriver($runs);
        $recordingBegan = $this->findRecordingBegan($runs);
        $inactiveTasks = $this->activity->findInactiveTasks();
        $models = [];
        foreach (PlannedTask::cases() as $task) {
            if (in_array($task, $inactiveTasks, true)) {
                continue;
            }
            $backlogs = $this->pickBacklogs($task, $depths);
            if ($this->isHidden($task, $runs, $now, $backlogs)) {
                continue;
            }
            $run = $runs[$task->value] ?? null;
            $expected = $this->resolveExpectedSeconds($task, $run?->getDriver() ?? $newestDriver);
            $models[] = new PlannedTaskStatusModel(
                $task,
                $run,
                $expected,
                $this->decideStatus($run, $this->buildLateSince($expected, $now), $backlogs, $recordingBegan),
                $backlogs,
            );
        }

        return $models;
    }

    private function resolveExpectedSeconds(PlannedTask $task, ?PlannedTaskDriver $driver): int
    {
        if ($driver === PlannedTaskDriver::Scheduler) {
            return $task->frequencySeconds();
        }

        return max($task->frequencySeconds(), $this->tickIntervalSeconds);
    }

    /**
     * @param list<QueueDepthModel> $depths
     *
     * @return list<QueueDepthModel>
     */
    private function pickBacklogs(PlannedTask $task, array $depths): array
    {
        $queues = $this->taskBacklogs->findQueues($task);

        return array_values(array_filter(
            $depths,
            static fn (QueueDepthModel $depth): bool => in_array($depth->queue, $queues, true),
        ));
    }

    private function buildLateSince(int $expected, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $limit = max(self::LATE_FACTOR * $expected, $expected + self::LATE_SLACK_SECONDS);

        return $now->modify(\sprintf('-%d seconds', $limit));
    }

    /** @param list<QueueDepthModel> $backlogs */
    private function decideStatus(
        ?PlannedTaskRun $run,
        \DateTimeImmutable $lateSince,
        array $backlogs,
        ?\DateTimeImmutable $recordingBegan,
    ): PlannedTaskStatus {
        if ($run !== null && $this->hasFailedLastAttempt($run)) {
            return PlannedTaskStatus::Failing;
        }
        if ($this->isLate($run, $lateSince, $recordingBegan)) {
            return PlannedTaskStatus::Late;
        }
        if ($this->isPilingUp($backlogs, $lateSince)) {
            return PlannedTaskStatus::PilingUp;
        }

        return PlannedTaskStatus::OnTime;
    }

    private function hasFailedLastAttempt(PlannedTaskRun $run): bool
    {
        $failedAt = $run->getFailedAt();
        $startedAt = $run->getStartedAt();

        return $failedAt !== null && ($startedAt === null || $failedAt >= $startedAt);
    }

    private function isLate(
        ?PlannedTaskRun $run,
        \DateTimeImmutable $lateSince,
        ?\DateTimeImmutable $recordingBegan,
    ): bool {
        if ($run === null) {
            return $recordingBegan !== null && $recordingBegan < $lateSince;
        }
        $keptUpAt = $run->getKeptUpAt();
        if ($keptUpAt === null || $keptUpAt < $lateSince) {
            return true;
        }
        $startedAt = $run->getStartedAt();

        return $startedAt !== null && $run->isUnfinished() && $startedAt < $lateSince;
    }

    /** @param list<QueueDepthModel> $backlogs */
    private function isPilingUp(array $backlogs, \DateTimeImmutable $lateSince): bool
    {
        foreach ($backlogs as $depth) {
            $oldest = $depth->queue->isOldestAWait() ? $depth->backlog->oldestQueuedAt : null;
            if ($oldest !== null && $oldest < $lateSince) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, PlannedTaskRun> $runs
     * @param list<QueueDepthModel> $backlogs
     */
    private function isHidden(PlannedTask $task, array $runs, \DateTimeImmutable $now, array $backlogs): bool
    {
        $soleDriver = $task->soleDriver();
        if ($soleDriver === null || $this->hasWaitingWork($backlogs)) {
            return false;
        }
        $since = $now->modify(self::DRIVER_SILENCE);
        foreach ($runs as $run) {
            if ($run->getDriver() === $soleDriver && ($this->findLastAttemptAt($run) ?? $since) > $since) {
                return false;
            }
        }

        return true;
    }

    /** @param list<QueueDepthModel> $backlogs */
    private function hasWaitingWork(array $backlogs): bool
    {
        foreach ($backlogs as $depth) {
            if ($depth->backlog->waiting > 0) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, PlannedTaskRun> $runs */
    private function findNewestDriver(array $runs): ?PlannedTaskDriver
    {
        $newest = null;
        $newestAt = null;
        foreach ($runs as $run) {
            $attemptAt = $this->findLastAttemptAt($run);
            if ($attemptAt !== null && ($newestAt === null || $attemptAt > $newestAt)) {
                $newest = $run->getDriver();
                $newestAt = $attemptAt;
            }
        }

        return $newest;
    }

    /** @param array<string, PlannedTaskRun> $runs */
    private function findRecordingBegan(array $runs): ?\DateTimeImmutable
    {
        $starts = array_filter(array_map(
            static fn (PlannedTaskRun $run): ?\DateTimeImmutable => $run->getStartedAt(),
            $runs,
        ));

        return $starts === [] ? null : min($starts);
    }

    private function findLastAttemptAt(PlannedTaskRun $run): ?\DateTimeImmutable
    {
        $attempts = array_filter([$run->getStartedAt(), $run->getMissedAt(), $run->getFailedAt()]);

        return $attempts === [] ? null : max($attempts);
    }
}
