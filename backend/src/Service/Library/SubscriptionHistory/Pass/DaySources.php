<?php

declare(strict_types=1);

namespace App\Service\Library\SubscriptionHistory\Pass;

use App\Service\Library\SubscriptionHistory\Model\DayCountModel;
use App\Service\Library\SubscriptionHistory\Model\DayCountsModel;
use App\Service\Library\SubscriptionHistory\Model\RetentionHorizonModel;
use App\Service\Library\SubscriptionHistory\Model\TrackedSubscriptionModel;

/** Where a subscription's day comes from: its stored row, a live count while the entries last, or nowhere. */
final readonly class DaySources
{
    public function __construct(private DayCountsModel $stored, private RetentionHorizonModel $horizon)
    {
    }

    public function contributes(TrackedSubscriptionModel $subscription, string $day): bool
    {
        return $day >= $subscription->createdDay;
    }

    public function isKnown(TrackedSubscriptionModel $subscription, string $day): bool
    {
        return $this->stored->has($subscription->subscriptionId, $day)
            || $this->horizon->isCountable($subscription, $day);
    }

    public function needsLive(TrackedSubscriptionModel $subscription, string $day): bool
    {
        return $this->contributes($subscription, $day)
            && !$this->stored->has($subscription->subscriptionId, $day)
            && $this->horizon->isCountable($subscription, $day);
    }

    /**
     * @param list<string> $dates oldest first
     *
     * @return list<string>
     */
    public function liveDays(TrackedSubscriptionModel $subscription, array $dates): array
    {
        return array_values(array_filter($dates, fn (string $day): bool => $this->needsLive($subscription, $day)));
    }

    /**
     * @param list<TrackedSubscriptionModel> $subscriptions
     * @param list<string>                   $dates oldest first
     *
     * @return array<int, string> subscription id => its oldest day to count live, for those with one
     */
    public function collectFirstLiveDays(array $subscriptions, array $dates): array
    {
        $firstLiveDays = [];
        foreach ($subscriptions as $subscription) {
            $firstLiveDay = $this->findFirstLiveDay($subscription, $dates);
            if ($firstLiveDay !== null) {
                $firstLiveDays[$subscription->subscriptionId] = $firstLiveDay;
            }
        }

        return $firstLiveDays;
    }

    /** @param list<string> $dates oldest first */
    private function findFirstLiveDay(TrackedSubscriptionModel $subscription, array $dates): ?string
    {
        foreach ($dates as $day) {
            if ($this->needsLive($subscription, $day)) {
                return $day;
            }
        }

        return null;
    }

    public function resolveDayCount(
        TrackedSubscriptionModel $subscription,
        string $day,
        DayCountsModel $live,
    ): DayCountModel {
        if ($this->stored->has($subscription->subscriptionId, $day)) {
            return $this->stored->findDayCount($subscription->subscriptionId, $day);
        }

        return $live->findDayCount($subscription->subscriptionId, $day);
    }
}
