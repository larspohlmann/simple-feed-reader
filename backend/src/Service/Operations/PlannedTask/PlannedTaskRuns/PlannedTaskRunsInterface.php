<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask\PlannedTaskRuns;

use App\Entity\PlannedTaskRun;

/** The stored run of every planned task that has run. */
interface PlannedTaskRunsInterface
{
    /** @return array<string, PlannedTaskRun> keyed by the task's value */
    public function findAllByTask(): array;
}
