<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;

final readonly class PlannedTaskExpectations
{
    private const int LATE_FACTOR = 2;
    private const int LATE_SLACK_SECONDS = 300;

    public function __construct(private int $tickIntervalSeconds)
    {
    }

    public function resolveExpectedSeconds(PlannedTask $task, ?PlannedTaskDriver $driver): int
    {
        if ($driver === PlannedTaskDriver::Scheduler) {
            return $task->frequencySeconds();
        }

        return max($task->frequencySeconds(), $this->tickIntervalSeconds);
    }

    public function resolveLateSeconds(int $expectedSeconds): int
    {
        return max(self::LATE_FACTOR * $expectedSeconds, $expectedSeconds + self::LATE_SLACK_SECONDS);
    }

    /** @param array<string, PlannedTaskRun> $runs */
    public function findNewestRun(array $runs): ?PlannedTaskRun
    {
        $newest = null;
        foreach ($runs as $run) {
            $attemptAt = $run->getLastAttemptAt();
            if ($attemptAt !== null && ($newest === null || $attemptAt > $newest->getLastAttemptAt())) {
                $newest = $run;
            }
        }

        return $newest;
    }
}
