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

    private function buildFailingRun(PlannedTask $task, string $lastGoodRunAgo): PlannedTaskRun
    {
        $run = $this->buildKeptUpRun($task, $lastGoodRunAgo);
        $this->stamp($run, 'startedAt', '-10 seconds');
        $this->stamp($run, 'failedAt', '-10 seconds');

        return $run;
    }

    private function stamp(PlannedTaskRun $run, string $field, ?string $ago): void
    {
        $now = new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC'));

        (new \ReflectionProperty(PlannedTaskRun::class, $field))
            ->setValue($run, $ago === null ? null : $now->modify($ago));
    }
}
