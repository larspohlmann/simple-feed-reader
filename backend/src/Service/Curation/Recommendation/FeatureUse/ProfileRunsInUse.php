<?php

declare(strict_types=1);

namespace App\Service\Curation\Recommendation\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\RecommendationSettingsRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class ProfileRunsInUse implements FeatureUseInterface
{
    public function __construct(
        private RecommendationSettingsRepository $settings,
        private NaiveUtcClock $clock,
    ) {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::ProfileRunsStart, PlannedTask::RecommendationRunsAdvance];
    }

    public function isInUse(): bool
    {
        return $this->settings->hasReadyWithProfileInterval($this->clock->now());
    }
}
