<?php

declare(strict_types=1);

namespace App\Service\Curation\YourStream\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\YourStreamStateRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class YourStreamInUse implements FeatureUseInterface
{
    public function __construct(
        private YourStreamStateRepository $states,
        private NaiveUtcClock $clock,
    ) {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::YourStream, PlannedTask::YourStreamWords];
    }

    public function isInUse(): bool
    {
        return $this->states->hasAnyEnabled($this->clock->now());
    }
}
