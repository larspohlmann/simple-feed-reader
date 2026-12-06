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
     * @param array<int, string>             $firstLiveDays subscription id => the oldest 'Y-m-d' day to count; a
     *                                                      subscription without one is not counted; every key
     *                                                      is the id of one of $subscriptions
     */
    public function countSince(array $subscriptions, array $firstLiveDays): DayCountsModel
    {
        $tally = new DayTally();
        $this->tallyArrivals($tally, $subscriptions, $firstLiveDays);
        $this->tallyReads($tally, $firstLiveDays);

        return $tally->counts();
    }

    /** @param array<int, string> $firstLiveDays */
    private function tallyReads(DayTally $tally, array $firstLiveDays): void
    {
        foreach ($this->activity->readCountsSince($firstLiveDays) as $reads) {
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
            $firstLiveDay = $firstLiveDays[$subscription->subscriptionId] ?? null;
            if ($firstLiveDay === null) {
                continue;
            }
            $subscribersByFeed[$subscription->feedId][] = $subscription;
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
