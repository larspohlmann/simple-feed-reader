<?php

declare(strict_types=1);

namespace App\Service\Social\Social\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\SocialAccountSyncRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class PrivateFeedSyncInUse implements FeatureUseInterface
{
    public function __construct(
        private SocialAccountSyncRepository $syncs,
        private NaiveUtcClock $clock,
    ) {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::PrivateFeedSync];
    }

    public function isInUse(): bool
    {
        return $this->syncs->hasAccountOfActiveOwner($this->clock->now());
    }
}
