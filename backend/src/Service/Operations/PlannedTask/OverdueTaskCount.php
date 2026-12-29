<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Operations\PlannedTask\PlannedTaskRuns\PlannedTaskRunsInterface;

final readonly class OverdueTaskCount
{
    private const int MINIMUM_SECONDS = 3600;

    public function __construct(
        private PlannedTaskRunsInterface $runs,
        private PlannedTaskExpectations $expectations,
        private PlannedTaskActivity $activity,
        private NaiveUtcClock $clock,
    ) {
    }

    public function countOverdue(): int
    {
        $overdueTasks = $this->findOverdueTasks();
        if ($overdueTasks === []) {
            return 0;
        }
        $inactiveTasks = $this->activity->findInactiveTasks();

        return count(array_filter(
            $overdueTasks,
            static fn (PlannedTask $task): bool => !in_array($task, $inactiveTasks, true),
        ));
    }

    /** @return list<PlannedTask> */
    private function findOverdueTasks(): array
    {
        $runs = $this->runs->findAllByTask();
        $now = $this->clock->now();
        $newestDriver = $this->expectations->findNewestDriver($runs);
        $overdueTasks = [];
        foreach ($runs as $run) {
            $task = $run->getTask();
            if ($this->isOverdue($run, $now) && $this->isRunBy($task, $newestDriver)) {
                $overdueTasks[] = $task;
            }
        }

        return $overdueTasks;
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
