<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\UserRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class TrendingInUse implements FeatureUseInterface
{
    public function __construct(
        private UserRepository $users,
        private NaiveUtcClock $clock,
    ) {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::Trending];
    }

    public function isInUse(): bool
    {
        return $this->users->hasActiveTrendingReader($this->clock->now());
    }
}
