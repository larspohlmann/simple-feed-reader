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
        $models = [];
        foreach (PlannedTask::cases() as $task) {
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
                $this->decideStatus($run, $expected, $backlogs, $now),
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

    /** @param list<QueueDepthModel> $backlogs */
    private function decideStatus(
        ?PlannedTaskRun $run,
        int $expected,
        array $backlogs,
        \DateTimeImmutable $now,
    ): PlannedTaskStatus {
        $limit = max(self::LATE_FACTOR * $expected, $expected + self::LATE_SLACK_SECONDS);
        if ($run !== null && $this->hasFailedLastAttempt($run)) {
            return PlannedTaskStatus::Failing;
        }
        if ($run === null || $this->isLate($run, $limit, $now)) {
            return PlannedTaskStatus::Late;
        }
        if ($this->isPilingUp($backlogs, $limit, $now)) {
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

    private function isLate(PlannedTaskRun $run, int $limit, \DateTimeImmutable $now): bool
    {
        $keptUpAt = $run->getKeptUpAt();
        if ($keptUpAt === null || $now->getTimestamp() - $keptUpAt->getTimestamp() > $limit) {
            return true;
        }
        $startedAt = $run->getStartedAt();
        $finishedAt = $run->getFinishedAt();
        $isUnfinished = $startedAt !== null && ($finishedAt === null || $startedAt > $finishedAt);

        return $isUnfinished && $now->getTimestamp() - $startedAt->getTimestamp() > $limit;
    }

    /** @param list<QueueDepthModel> $backlogs */
    private function isPilingUp(array $backlogs, int $limit, \DateTimeImmutable $now): bool
    {
        foreach ($backlogs as $depth) {
            $oldest = $depth->queue->isOldestAWait() ? $depth->backlog->oldestQueuedAt : null;
            if ($oldest !== null && $now->getTimestamp() - $oldest->getTimestamp() > $limit) {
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
        $soleDriver = match (true) {
            $task->isSchedulerOnly() => PlannedTaskDriver::Scheduler,
            $task->isTickOnly() => PlannedTaskDriver::Tick,
            default => null,
        };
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

    private function findLastAttemptAt(PlannedTaskRun $run): ?\DateTimeImmutable
    {
        $attempts = array_filter([$run->getStartedAt(), $run->getMissedAt(), $run->getFailedAt()]);

        return $attempts === [] ? null : max($attempts);
    }
}
