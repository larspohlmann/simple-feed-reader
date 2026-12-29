<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Operations\PlannedTask\Model\OverdueTasksModel;
use App\Service\Operations\PlannedTask\Model\StoppedDriverModel;
use App\Service\Operations\PlannedTask\PlannedTaskRuns\PlannedTaskRunsInterface;

final readonly class OverdueTasks
{
    private const int MINIMUM_SECONDS = 3600;

    public function __construct(
        private PlannedTaskRunsInterface $runs,
        private PlannedTaskExpectations $expectations,
        private PlannedTaskActivity $activity,
        private NaiveUtcClock $clock,
    ) {
    }

    public function findOverdue(): OverdueTasksModel
    {
        $runs = $this->runs->findAllByTask();
        $now = $this->clock->now();
        $newestRun = $this->expectations->findNewestRun($runs);
        $lapsedTasks = $this->findLapsedTasks($runs, $now, $newestRun?->getDriver());

        return new OverdueTasksModel(
            array_values(array_filter($lapsedTasks, $this->activity->isActive(...))),
            $this->findStoppedDriver($newestRun, $now),
        );
    }

    /**
     * @param array<string, PlannedTaskRun> $runs
     *
     * @return list<PlannedTask>
     */
    private function findLapsedTasks(array $runs, \DateTimeImmutable $now, ?PlannedTaskDriver $newestDriver): array
    {
        $lapsedTasks = [];
        foreach ($runs as $run) {
            $task = $run->getTask();
            if ($this->isOverdue($run, $now) && $this->isRunBy($task, $newestDriver)) {
                $lapsedTasks[] = $task;
            }
        }

        return $lapsedTasks;
    }

    private function findStoppedDriver(?PlannedTaskRun $newestRun, \DateTimeImmutable $now): ?StoppedDriverModel
    {
        $since = $newestRun?->getLastAttemptAt();
        if ($since === null || $since >= $now->modify(\sprintf('-%d seconds', self::MINIMUM_SECONDS))) {
            return null;
        }

        return new StoppedDriverModel($newestRun->getDriver(), $since);
    }

    private function isRunBy(PlannedTask $task, ?PlannedTaskDriver $driver): bool
    {
        $soleDriver = $task->soleDriver();

        return $soleDriver === null || $soleDriver === $driver;
    }

    private function isOverdue(PlannedTaskRun $run, \DateTimeImmutable $now): bool
    {
        $keptUpAt = $run->getKeptUpAt();
        if ($keptUpAt === null) {
            return false;
        }
        $expected = $this->expectations->resolveExpectedSeconds($run->getTask(), $run->getDriver());
        $limit = max(self::MINIMUM_SECONDS, $this->expectations->resolveLateSeconds($expected));

        return $keptUpAt < $now->modify(\sprintf('-%d seconds', $limit));
    }
}
