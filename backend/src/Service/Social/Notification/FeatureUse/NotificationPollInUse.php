<?php

declare(strict_types=1);

namespace App\Service\Social\Notification\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\SocialNotificationPollRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\FeatureUse\FeatureUseInterface;

final readonly class NotificationPollInUse implements FeatureUseInterface
{
    public function __construct(
        private SocialNotificationPollRepository $polls,
        private NaiveUtcClock $clock,
    ) {
    }

    public function plannedTasks(): array
    {
        return [PlannedTask::NotificationPoll];
    }

    public function isInUse(): bool
    {
        return $this->polls->hasConnectedAccountOfActiveOwner($this->clock->now());
    }
}
