<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;

trait BuildsPlannedTaskRuns
{
    private const string NOW = '2026-12-14 10:00:00';

    abstract private function defaultDriver(): PlannedTaskDriver;

    private function buildKeptUpRun(PlannedTask $task, string $ago, ?PlannedTaskDriver $driver = null): PlannedTaskRun
    {
        $run = new PlannedTaskRun($task, $driver ?? $this->defaultDriver());
        $this->stamp($run, 'startedAt', $ago);
        $this->stamp($run, 'finishedAt', $ago);
        $this->stamp($run, 'keptUpAt', $ago);

        return $run;
    }

    private function stamp(PlannedTaskRun $run, string $field, ?string $ago): void
    {
        (new \ReflectionProperty(PlannedTaskRun::class, $field))
            ->setValue($run, $ago === null ? null : $this->at($ago));
    }

    private function at(string $ago): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC'))->modify($ago);
    }
}
