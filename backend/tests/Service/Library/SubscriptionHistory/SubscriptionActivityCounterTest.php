<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\SubscriptionHistory;

use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\RetentionWindows;
use App\Entity\Subscription;
use App\Entity\SubscriptionDay;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Service\Library\SubscriptionHistory\Model\ActivityDayModel;
use App\Service\Library\SubscriptionHistory\Model\FeedArrivalRateModel;
use App\Service\Library\SubscriptionHistory\Support\UtcDay;
use App\Tests\DbTestCase;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SubscriptionHistoryFixtures;

/** Now is 2026-10-25 12:00 UTC: the window runs 2026-09-26 … 2026-10-25. */
final class SubscriptionActivityCounterTest extends DbTestCase
{
    use SubscriptionHistoryFixtures;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = new User('counter@example.com', new \DateTimeImmutable('2026-01-01 00:00:00'));
        $this->entityManager->persist($this->user);
    }

    private function subscribeTo(string $url, string $at): Subscription
    {
        return $this->subscribe($this->user, new Feed($url), $at);
    }

    private function subscribeToBluesky(string $handle, string $at): Subscription
    {
        $subscription = $this->subscribeTo(\sprintf('https://bsky.app/profile/%s.bsky.social/rss', $handle), $at);
        $this->entityManager->flush();
        self::assertSame(SocialNetwork::Bluesky, $subscription->getFeed()->getNetwork());

        return $subscription;
    }

    private function arrivalsOn(Subscription $subscription, string $day, int $count): void
    {
        for ($index = 0; $index < $count; ++$index) {
            $guid = \sprintf('%d-%s-%d', spl_object_id($subscription), $day, $index);
            $this->arrival($subscription->getFeed(), $guid, $day . ' 10:00:00');
        }
    }

    /** @return array<int, float> subscription id => daily average, busiest first */
    private function topFeedsByArrivals(): array
    {
        $this->entityManager->flush();
        $activity = $this->historyWiring('2026-10-25 12:00:00')->counter()->lastDays($this->user);
        $rates = [];
        foreach ($activity->topFeedsByArrivals as $rate) {
            self::assertInstanceOf(FeedArrivalRateModel::class, $rate);
            $rates[$rate->subscriptionId] = $rate->dailyAverage;
        }

        return $rates;
    }

    private function storeDays(Subscription $subscription, int $arrived, int $read, string ...$skippedDays): void
    {
        for ($day = '2026-09-26'; $day < '2026-10-25'; $day = UtcDay::shift($day, 1)) {
            if (!\in_array($day, $skippedDays, true)) {
                $this->entityManager->persist(new SubscriptionDay($subscription, UtcDay::start($day), $arrived, $read));
            }
        }
    }

    private function openedOn(Subscription $subscription, string $createdAt, string $viewedAt): void
    {
        $guid = \sprintf('opened-%d-%s', spl_object_id($subscription), $viewedAt);
        $state = new EntryState($this->user, $this->arrival($subscription->getFeed(), $guid, $createdAt));
        $state->markViewed(new \DateTimeImmutable($viewedAt));
        $this->entityManager->persist($state);
    }

    /**
     * @param array<string, array{int, int}> $exceptions date => [arrived, read]
     *
     * @return array<string, array{int|null, int|null}>
     */
    private static function expectedDays(array $exceptions, int $arrived, int $read): array
    {
        $days = [];
        for ($day = '2026-09-26'; $day <= '2026-10-25'; $day = UtcDay::shift($day, 1)) {
            $days[$day] = $exceptions[$day] ?? [$arrived, $read];
        }

        return $days;
    }

    /** @return array<string, array{int|null, int|null}> */
    private function countedDays(): array
    {
        return array_map(static fn (ActivityDayModel $day): array => [$day->arrived(), $day->read()], $this->byDate());
    }

    /** @return array<string, ActivityDayModel> */
    private function byDate(): array
    {
        $days = [];
        foreach ($this->historyWiring('2026-10-25 12:00:00')->counter()->lastDays($this->user)->days as $day) {
            $days[$day->date] = $day;
        }

        return $days;
    }

    public function testThirtyDaysEndingTodayAndTodayIsLive(): void
    {
        $plain = $this->subscribeTo('https://example.com/a.xml', '2026-09-01 00:00:00');
        $this->arrival($plain->getFeed(), 'today', '2026-10-25 09:00:00');
        $this->entityManager->flush();

        $days = $this->byDate();

        self::assertCount(30, $days);
        self::assertSame('2026-09-26', array_key_first($days));
        self::assertSame(1, $days['2026-10-25']->arrived());
    }

    public function testStoredRowsWinAndLiveFillsTheRest(): void
    {
        $plain = $this->subscribeTo('https://example.com/b.xml', '2026-09-01 00:00:00');
        $this->entityManager->persist(new SubscriptionDay($plain, UtcDay::start('2026-10-20'), 40, 3));
        $this->arrival($plain->getFeed(), 'pruned-later', '2026-10-20 10:00:00');
        $this->arrival($plain->getFeed(), 'live', '2026-10-21 10:00:00');
        $this->entityManager->flush();

        $days = $this->byDate();

        self::assertSame(40, $days['2026-10-20']->arrived());
        self::assertSame(3, $days['2026-10-20']->read());
        self::assertSame(1, $days['2026-10-21']->arrived());
    }

    public function testASocialSubscriptionContributesNothingToTheDaysTheAverageOrTheRanking(): void
    {
        $plain = $this->subscribeTo('https://example.com/c.xml', '2026-09-01 00:00:00');
        $bluesky = $this->subscribeToBluesky('home', '2026-09-01 00:00:00');
        $this->arrivalsOn($bluesky, '2026-10-24', 70);
        $this->arrivalsOn($plain, '2026-10-10', 1);
        $this->arrivalsOn($plain, '2026-10-24', 7);
        $opened = new EntryState($this->user, $this->arrival($bluesky->getFeed(), 'opened', '2026-10-20 08:00:00'));
        $opened->markViewed(new \DateTimeImmutable('2026-10-24 09:00:00'));
        $this->entityManager->persist($opened);
        $this->entityManager->flush();

        $activity = $this->historyWiring('2026-10-25 12:00:00')->counter()->lastDays($this->user);
        $days = array_column(array_map(
            static fn (ActivityDayModel $day): array => [$day->date, $day->arrived(), $day->read()],
            $activity->days,
        ), null, 0);

        self::assertSame(['2026-10-10', 1, 0], $days['2026-10-10']);
        self::assertSame(['2026-10-24', 7, 0], $days['2026-10-24']);
        self::assertSame(1.0, $activity->arrivedDailyAverage());
        self::assertSame([$plain->requireId()], array_map(
            static fn (FeedArrivalRateModel $rate): int => $rate->subscriptionId,
            $activity->topFeedsByArrivals,
        ));
    }

    public function testAPrunedDayWithoutAStoredRowIsUnknownAndALaterSubscriptionLeavesEarlierDaysKnown(): void
    {
        $this->retentionSettings()->update(new RetentionWindows(entryDays: 5, socialDays: 5));
        $this->subscribeTo('https://example.com/late.xml', '2026-10-22 00:00:00');
        $old = $this->subscribeTo('https://example.com/old.xml', '2026-09-01 00:00:00');
        $this->entityManager->persist(new SubscriptionDay($old, UtcDay::start('2026-10-18'), 12, 0));
        $this->arrival($old->getFeed(), 'pruned', '2026-10-10 10:00:00');
        $this->entityManager->flush();

        $days = $this->byDate();

        self::assertNull($days['2026-10-10']->arrived());
        self::assertSame(12, $days['2026-10-18']->arrived());
    }

    public function testAnAccountWithoutSubscriptionsHasThirtyKnownZeroDays(): void
    {
        $this->entityManager->flush();

        $days = $this->byDate();

        self::assertCount(30, $days);
        $arrivals = array_map(static fn (ActivityDayModel $day): ?int => $day->arrived(), $days);
        self::assertSame([0], array_values(array_unique($arrivals)));
    }

    public function testRanksSubscriptionsByTheirMeanArrivalsOverTheSevenCompletedDays(): void
    {
        $steady = $this->subscribeTo('https://example.com/steady.xml', '2026-09-01 00:00:00');
        $trickle = $this->subscribeTo('https://example.com/trickle.xml', '2026-09-01 00:00:00');
        $busy = $this->subscribeTo('https://example.com/busy.xml', '2026-09-01 00:00:00');
        $silent = $this->subscribeTo('https://example.com/silent.xml', '2026-09-01 00:00:00');
        $this->arrivalsOn($steady, '2026-10-18', 7);
        $this->arrivalsOn($steady, '2026-10-24', 7);
        $this->arrivalsOn($trickle, '2026-10-20', 7);
        $this->arrivalsOn($trickle, '2026-10-25', 100);
        $this->arrivalsOn($busy, '2026-10-22', 21);
        $this->arrivalsOn($silent, '2026-10-17', 50);

        $rates = $this->topFeedsByArrivals();

        self::assertSame(
            [$busy->requireId() => 3.0, $steady->requireId() => 2.0, $trickle->requireId() => 1.0],
            $rates,
        );
    }

    public function testASubscriptionCreatedThisWeekAveragesOverTheDaysSinceItsCreation(): void
    {
        $recent = $this->subscribeTo('https://example.com/recent.xml', '2026-10-22 08:00:00');
        $this->arrivalsOn($recent, '2026-10-22', 30);
        $this->arrivalsOn($recent, '2026-10-23', 6);

        $rates = $this->topFeedsByArrivals();

        self::assertSame([$recent->requireId() => 2.0], $rates);
    }

    public function testKeepsTheFiveBusiestAndBreaksTiesByTheOlderSubscription(): void
    {
        $subscriptions = [];
        foreach ([1, 2, 3, 3, 5, 6] as $index => $weeklyArrivals) {
            $subscriptions[$index] = $this->subscribeTo("https://example.com/ranked-$index.xml", '2026-09-01 00:00:00');
            $this->arrivalsOn($subscriptions[$index], '2026-10-21', $weeklyArrivals * 7);
        }

        $rates = $this->topFeedsByArrivals();

        self::assertSame(
            [
                $subscriptions[5]->requireId(),
                $subscriptions[4]->requireId(),
                $subscriptions[2]->requireId(),
                $subscriptions[3]->requireId(),
                $subscriptions[1]->requireId(),
            ],
            array_keys($rates),
        );
    }

    public function testAveragesOverTheKnownDaysOnlyOnceRetentionHasPrunedTheOlderOnes(): void
    {
        $this->retentionSettings()->update(new RetentionWindows(entryDays: 5, socialDays: 5));
        $pruned = $this->subscribeTo('https://example.com/pruned.xml', '2026-09-01 00:00:00');
        $this->entityManager->persist(new SubscriptionDay($pruned, UtcDay::start('2026-10-18'), 12, 0));
        $this->arrivalsOn($pruned, '2026-10-19', 40);
        $this->arrivalsOn($pruned, '2026-10-22', 8);

        $rates = $this->topFeedsByArrivals();

        self::assertSame([$pruned->requireId() => 4.0], $rates);
    }

    public function testMixesStoredHistoryARecentSubscriptionAndAGapIntoTheSameNumbers(): void
    {
        $stored = $this->subscribeTo('https://example.com/stored.xml', '2026-09-01 00:00:00');
        $this->storeDays($stored, 2, 1, '2026-10-24');
        $this->entityManager->persist(new SubscriptionDay($stored, UtcDay::start('2026-10-24'), 5, 0));
        $this->arrivalsOn($stored, '2026-10-24', 1);
        $this->arrivalsOn($stored, '2026-10-25', 3);
        $recent = $this->subscribeTo('https://example.com/recent-mix.xml', '2026-10-21 08:00:00');
        $this->arrivalsOn($recent, '2026-10-21', 2);
        $this->arrivalsOn($recent, '2026-10-22', 3);
        $this->arrivalsOn($recent, '2026-10-24', 2);
        $this->arrivalsOn($recent, '2026-10-25', 1);
        $this->openedOn($recent, '2026-10-22 09:00:00', '2026-10-23 09:00:00');
        $gapped = $this->subscribeTo('https://example.com/gapped.xml', '2026-09-01 00:00:00');
        $this->storeDays($gapped, 1, 0, '2026-10-15', '2026-10-16', '2026-10-17');
        $this->arrivalsOn($gapped, '2026-10-16', 4);
        $this->arrivalsOn($gapped, '2026-10-10', 7);
        $this->openedOn($gapped, '2026-10-16 09:00:00', '2026-10-17 10:00:00');
        $bluesky = $this->subscribeToBluesky('mixed', '2026-09-01 00:00:00');
        $this->arrivalsOn($bluesky, '2026-10-16', 50);
        $this->arrivalsOn($bluesky, '2026-10-25', 20);
        $this->entityManager->flush();

        self::assertSame(self::expectedDays([
            '2026-10-15' => [2, 1],
            '2026-10-16' => [7, 1],
            '2026-10-17' => [2, 2],
            '2026-10-22' => [7, 1],
            '2026-10-23' => [3, 2],
            '2026-10-24' => [8, 0],
            '2026-10-25' => [4, 0],
        ], 3, 1), $this->countedDays());
        self::assertSame(
            [$stored->requireId() => 17 / 7, $recent->requireId() => 1.5, $gapped->requireId() => 1.0],
            $this->topFeedsByArrivals(),
        );
    }

    public function testAFreshInstallWithoutHistoryCountsEverySubscriptionLiveFromItsOwnSubscribeDay(): void
    {
        $old = $this->subscribeTo('https://example.com/fresh-old.xml', '2026-09-01 00:00:00');
        $this->arrivalsOn($old, '2026-09-20', 4);
        $this->arrivalsOn($old, '2026-09-26', 1);
        $this->arrivalsOn($old, '2026-10-05', 2);
        $this->arrivalsOn($old, '2026-10-25', 1);
        $this->openedOn($old, '2026-09-20 09:00:00', '2026-10-19 09:00:00');
        $october = $this->subscribeTo('https://example.com/fresh-october.xml', '2026-10-05 09:00:00');
        $this->arrivalsOn($october, '2026-10-05', 3);
        $this->arrivalsOn($october, '2026-10-06', 1);
        $this->arrivalsOn($october, '2026-10-20', 2);
        $late = $this->subscribeTo('https://example.com/fresh-late.xml', '2026-10-20 10:00:00');
        $this->arrivalsOn($late, '2026-10-20', 5);
        $this->arrivalsOn($late, '2026-10-21', 1);
        $this->openedOn($late, '2026-10-18 09:00:00', '2026-10-19 08:00:00');
        $this->openedOn($late, '2026-10-20 11:00:00', '2026-10-22 08:00:00');
        $today = $this->subscribeTo('https://example.com/fresh-today.xml', '2026-10-25 06:00:00');
        $this->arrivalsOn($today, '2026-10-25', 2);
        $this->entityManager->flush();

        self::assertSame(self::expectedDays([
            '2026-09-26' => [1, 0],
            '2026-10-05' => [2, 0],
            '2026-10-06' => [1, 0],
            '2026-10-18' => [0, 0],
            '2026-10-19' => [0, 1],
            '2026-10-20' => [2, 0],
            '2026-10-21' => [1, 0],
            '2026-10-22' => [0, 1],
            '2026-10-25' => [1, 0],
        ], 0, 0), $this->countedDays());
    }

    public function testTheLiveCountIsOneArrivalAndOneReadStatementHoweverManySubscriptionsItCovers(): void
    {
        foreach (['few' => 3, 'many' => 12] as $label => $subscriptionCount) {
            for ($index = 0; $index < $subscriptionCount; ++$index) {
                $subscription = $this->subscribeTo(
                    \sprintf('https://example.com/%s-%d.xml', $label, $index),
                    UtcDay::shift('2026-10-24', -2 * $index) . ' 08:00:00',
                );
                $this->arrivalsOn($subscription, '2026-10-24', 1);
            }
            $this->entityManager->flush();
            $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
            self::assertInstanceOf(QueryRecorder::class, $recorder);
            $recorder->reset();

            $this->byDate();

            self::assertCount(1, $recorder->queriesMatching('FROM entry '), $label);
            self::assertCount(1, $recorder->queriesMatching('FROM entry_state '), $label);
        }
    }
}
