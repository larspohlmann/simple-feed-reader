<?php

declare(strict_types=1);

namespace App\Service\Library\Search\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\SavedSearchRepository;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;
use App\Service\Library\Search\Membership\SettledCeiling;

final readonly class SavedSearchesInUse implements FeatureUseInterface
{
    public function __construct(
        private SavedSearchRepository $searches,
        private SettledCeiling $settledCeiling,
    ) {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::SavedSearchMemberships];
    }

    public function isInUse(): bool
    {
        return $this->searches->hasBelowMark($this->settledCeiling->readSettledCeiling());
    }
}
