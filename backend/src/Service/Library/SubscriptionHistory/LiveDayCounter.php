<?php

declare(strict_types=1);

namespace App\Service\Library\SubscriptionHistory;

use App\Repository\SubscriptionActivityRepository;
use App\Service\Library\SubscriptionHistory\Model\DayCountModel;
use App\Service\Library\SubscriptionHistory\Model\DayCountsModel;
use App\Service\Library\SubscriptionHistory\Model\TrackedSubscriptionModel;
use App\Service\Library\SubscriptionHistory\Pass\DayTally;

/** Counts days straight from entries and entry states, which only works while retention still holds them. */
final readonly class LiveDayCounter
{
    public function __construct(private SubscriptionActivityRepository $activity)
    {
    }

    /**
     * @param list<TrackedSubscriptionModel> $subscriptions
     * @param array<int, string>             $firstLiveDays subscription id => the oldest 'Y-m-d' day to count
     */
    public function countSince(array $subscriptions, array $firstLiveDays): DayCountsModel
    {
        $tally = new DayTally();
        $counted = array_values(array_filter(
            $subscriptions,
            static fn (TrackedSubscriptionModel $subscription): bool
                => isset($firstLiveDays[$subscription->subscriptionId]),
        ));
        $this->tallyArrivals($tally, $counted, $firstLiveDays);
        $this->tallyReads($tally, $counted, $firstLiveDays);

        return $tally->counts();
    }

    /**
     * @param list<TrackedSubscriptionModel> $subscriptions
     * @param array<int, string>             $firstLiveDays
     */
    private function tallyReads(DayTally $tally, array $subscriptions, array $firstLiveDays): void
    {
        $sinceDayBySubscription = [];
        foreach ($subscriptions as $subscription) {
            $sinceDayBySubscription[$subscription->subscriptionId] = $firstLiveDays[$subscription->subscriptionId];
        }
        foreach ($this->activity->readCountsSince($sinceDayBySubscription) as $reads) {
            $tally->add($reads['subscriptionId'], $reads['day'], new DayCountModel(0, $reads['count']));
        }
    }

    /**
     * @param list<TrackedSubscriptionModel> $subscriptions
     * @param array<int, string>             $firstLiveDays
     */
    private function tallyArrivals(DayTally $tally, array $subscriptions, array $firstLiveDays): void
    {
        $subscribersByFeed = [];
        $sinceDayByFeed = [];
        foreach ($subscriptions as $subscription) {
            $subscribersByFeed[$subscription->feedId][] = $subscription;
            $firstLiveDay = $firstLiveDays[$subscription->subscriptionId];
            $feedSinceDay = $sinceDayByFeed[$subscription->feedId] ?? $firstLiveDay;
            $sinceDayByFeed[$subscription->feedId] = min($feedSinceDay, $firstLiveDay);
        }

        foreach ($this->activity->arrivalCountsSince($sinceDayByFeed) as $arrivals) {
            $subscribers = array_filter(
                $subscribersByFeed[$arrivals['feedId']],
                static fn (TrackedSubscriptionModel $subscriber): bool => $arrivals['day'] > $subscriber->createdDay,
            );
            foreach ($subscribers as $subscriber) {
                $tally->add($subscriber->subscriptionId, $arrivals['day'], new DayCountModel($arrivals['count'], 0));
            }
        }
    }
}
