<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;

final readonly class PlannedTaskExpectations
{
    private const string DRIVER_SILENCE = '-24 hours';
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
    public function isSoleDriverSilent(PlannedTask $task, array $runs, \DateTimeImmutable $now): bool
    {
        $soleDriver = $task->soleDriver();
        if ($soleDriver === null) {
            return false;
        }
        $since = $now->modify(self::DRIVER_SILENCE);
        foreach ($runs as $run) {
            if ($run->getDriver() === $soleDriver && ($run->getLastAttemptAt() ?? $since) > $since) {
                return false;
            }
        }

        return true;
    }
}
