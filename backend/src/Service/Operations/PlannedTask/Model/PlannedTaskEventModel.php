<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask\Model;

use App\Enum\PlannedTask;
use App\Enum\PlannedTaskDriver;

final readonly class PlannedTaskEventModel
{
    public function __construct(
        public PlannedTask $task,
        public PlannedTaskDriver $driver,
        public \DateTimeImmutable $at,
    ) {
    }
}
