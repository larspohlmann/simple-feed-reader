<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask\Model;

use App\Enum\PlannedTask;

final readonly class OverdueTasksModel
{
    /** @param list<PlannedTask> $tasks */
    public function __construct(
        public array $tasks,
        public ?StoppedDriverModel $stopped,
    ) {
    }
}
