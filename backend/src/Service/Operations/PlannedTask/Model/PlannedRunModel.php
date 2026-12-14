<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask\Model;

use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;

final readonly class PlannedRunModel
{
    /** @param list<PlannedTask> $tasks */
    public function __construct(
        public PlannedTaskDriver $driver,
        public array $tasks,
    ) {
    }
}
