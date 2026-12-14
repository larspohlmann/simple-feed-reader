<?php

declare(strict_types=1);

namespace App\Service\Library\Search\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\SavedSearchRepository;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class SavedSearchesInUse implements FeatureUseInterface
{
    public function __construct(private SavedSearchRepository $searches)
    {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::SavedSearchMemberships];
    }

    public function isInUse(): bool
    {
        return $this->searches->hasSavedSearch();
    }
}
