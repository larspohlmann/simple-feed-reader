<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\PlannedTaskRun;
use App\Service\Operations\PlannedTask\PlannedTaskRuns\PlannedTaskRunsInterface;

final readonly class StubPlannedTaskRuns implements PlannedTaskRunsInterface
{
    /** @param array<string, PlannedTaskRun> $runs */
    public function __construct(private array $runs)
    {
    }

    public function findAllByTask(): array
    {
        return $this->runs;
    }
}
