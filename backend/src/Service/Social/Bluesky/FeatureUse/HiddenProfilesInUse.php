<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\RefusedProfileSubscriptionRepository;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class HiddenProfilesInUse implements FeatureUseInterface
{
    public function __construct(private RefusedProfileSubscriptionRepository $refusedSubscriptions)
    {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::HiddenProfiles];
    }

    public function isInUse(): bool
    {
        return $this->refusedSubscriptions->hasSubscriptionOnRefusedBlueskyProfileFeed();
    }
}
