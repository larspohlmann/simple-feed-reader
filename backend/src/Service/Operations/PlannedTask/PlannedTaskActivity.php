<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask;

use App\Enum\PlannedTask;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class PlannedTaskActivity
{
    /** @param iterable<FeatureUseInterface> $features */
    public function __construct(
        #[AutowireIterator('app.feature_use')]
        private iterable $features,
    ) {
    }

    public function isActive(PlannedTask $task): bool
    {
        $hasCheck = false;

        foreach ($this->features as $feature) {
            if (!in_array($task, $feature->plannedTasks(), true)) {
                continue;
            }

            if ($feature->isInUse()) {
                return true;
            }

            $hasCheck = true;
        }

        return !$hasCheck;
    }

    /** @return list<PlannedTask> */
    public function findInactiveTasks(): array
    {
        $checkedTasks = [];
        $usedTasks = [];
        foreach ($this->features as $feature) {
            $checkedTasks = [...$checkedTasks, ...$feature->plannedTasks()];
            if ($feature->isInUse()) {
                $usedTasks = [...$usedTasks, ...$feature->plannedTasks()];
            }
        }

        return array_values(array_filter(
            PlannedTask::cases(),
            static fn (PlannedTask $task): bool => in_array($task, $checkedTasks, true)
                && !in_array($task, $usedTasks, true),
        ));
    }
}
