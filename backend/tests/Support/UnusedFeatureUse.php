<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Enum\PlannedTask;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final class UnusedFeatureUse implements FeatureUseInterface
{
    public int $questions = 0;

    /** @var non-empty-list<PlannedTask> */
    private readonly array $tasks;

    public function __construct(PlannedTask $first, PlannedTask ...$others)
    {
        $this->tasks = [$first, ...array_values($others)];
    }

    public function plannedTasks(): array
    {
        return $this->tasks;
    }

    public function isInUse(): bool
    {
        ++$this->questions;

        return false;
    }
}
