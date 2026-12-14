<?php

declare(strict_types=1);

namespace App\Service\Curation\StoryAi\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\UserRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class StoryTitlesInUse implements FeatureUseInterface
{
    public function __construct(
        private UserRepository $users,
        private NaiveUtcClock $clock,
    ) {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::StoryAi];
    }

    public function isInUse(): bool
    {
        return $this->users->hasActiveTrendingReaderWithTitleConnection($this->clock->now());
    }
}
