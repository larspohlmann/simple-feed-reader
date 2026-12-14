<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask\Model;

use App\Entity\PlannedTaskRun;
use App\Enum\PlannedTask;
use App\Service\Operations\Queue\Model\QueueDepthModel;

final readonly class PlannedTaskStatusModel
{
    /** @param list<QueueDepthModel> $backlogs */
    public function __construct(
        public PlannedTask $task,
        /** @noinspection AutowireWrongClass Built with new, never autowired */
        public ?PlannedTaskRun $run,
        public int $expectedSeconds,
        public PlannedTaskStatus $status,
        public array $backlogs,
    ) {
    }
}
