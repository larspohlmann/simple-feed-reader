<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask\PlannedTaskRuns;

use App\Entity\PlannedTaskRun;

interface PlannedTaskRunsInterface
{
    /** @return array<string, PlannedTaskRun> keyed by the task's value */
    public function findAllByTask(): array;
}
