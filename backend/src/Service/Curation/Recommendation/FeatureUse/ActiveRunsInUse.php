<?php

declare(strict_types=1);

namespace App\Service\Curation\Recommendation\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\ProfileRunRepository;
use App\Repository\RecommendationRunRepository;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class ActiveRunsInUse implements FeatureUseInterface
{
    public function __construct(
        private RecommendationRunRepository $runs,
        private ProfileRunRepository $profileRuns,
    ) {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::RecommendationRunsAdvance];
    }

    public function isInUse(): bool
    {
        return $this->runs->hasActiveRun() || $this->profileRuns->hasActiveRun();
    }
}
