<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\SubscriptionHistory;

use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\SubscriptionDay;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Service\Library\SubscriptionHistory\SubscriptionHistoryRecorder;
use App\Service\Library\SubscriptionHistory\Support\UtcDay;
use App\Tests\DbTestCase;
use App\Tests\Support\SubscriptionHistoryFixtures;

/** Now is 2026-10-25 12:00 UTC; default retention, so plain feeds reach back 90 days and social ones to 2026-10-19. */
final class SubscriptionHistoryRecorderTest extends DbTestCase
{
    use SubscriptionHistoryFixtures;

    private function recorder(): SubscriptionHistoryRecorder
    {
        return $this->historyWiring('2026-10-25 12:00:00')->recorder();
    }

    /** @return list<string> */
    private function recordedDays(Subscription $subscription): array
    {
        $days = array_map(
            static fn (SubscriptionDay $row): string => UtcDay::fromInstant($row->getDay()),
            $this->storedDays()->findBy(['subscription' => $subscription]),
        );
        sort($days);

        return $days;
    }

    /** @return array<string, array{int, int}> day => [arrived, read] */
    private function recordedCounts(Subscription $subscription): array
    {
        $counts = [];
        foreach ($this->storedDays()->findBy(['subscription' => $subscription]) as $row) {
            $counts[UtcDay::fromInstant($row->getDay())] = [$row->getArrived(), $row->getReadCount()];
        }
        ksort($counts);

        return $counts;
    }

    private function storeEveryCompletedDayBut(Subscription $subscription, string ...$skippedDays): void
    {
        for ($day = '2026-09-26'; $day < '2026-10-25'; $day = UtcDay::shift($day, 1)) {
            if (!\in_array($day, $skippedDays, true)) {
                $this->entityManager->persist(new SubscriptionDay($subscription, UtcDay::start($day), 9, 9));
            }
        }
    }

    public function testRecordsEveryCompletedDayFromTheSubscribeDayWithTheSubscribeDayAtZeroArrivals(): void
    {
        $subscription = $this->subscriptionOfNewUser('fresh@example.com', '2026-10-22 08:00:00');
        $backlog = $this->arrival($subscription->getFeed(), 'backlog', '2026-10-22 08:00:01');
        $this->arrival($subscription->getFeed(), 'first-real', '2026-10-23 10:00:00');
        $state = new EntryState($subscription->getUser(), $backlog);
        $state->markViewed(new \DateTimeImmutable('2026-10-23 11:00:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $written = $this->recorder()->recordCompletedDays();

        self::assertSame(3, $written);
        self::assertSame(['2026-10-22', '2026-10-23', '2026-10-24'], $this->recordedDays($subscription));
        $stored = $this->storedDays()->since([$subscription->requireId()], '2026-10-22');
        self::assertSame(0, $stored->findDayCount($subscription->requireId(), '2026-10-22')->arrived);
        self::assertSame(1, $stored->findDayCount($subscription->requireId(), '2026-10-23')->arrived);
        self::assertSame(0, $stored->findDayCount($subscription->requireId(), '2026-10-22')->read);
        self::assertSame(1, $stored->findDayCount($subscription->requireId(), '2026-10-23')->read);
    }

    public function testBackfillsAtMostTheThirtyDayWindowForAnOldPlainFeed(): void
    {
        $subscription = $this->subscriptionOfNewUser('old@example.com', '2026-01-01 00:00:00');
        $this->entityManager->flush();

        $this->recorder()->recordCompletedDays();

        $days = $this->recordedDays($subscription);
        self::assertCount(29, $days);
        self::assertSame('2026-09-26', $days[0]);
        self::assertSame('2026-10-24', $days[28]);
    }

    public function testASocialFeedIsRecordedOnlyBackToItsRetentionHorizon(): void
    {
        $subscription = $this->subscriptionOfNewUser(
            'timeline@example.com',
            '2026-01-01 00:00:00',
            'https://bsky.app/profile/timeline.bsky.social/rss',
        );
        $this->entityManager->flush();
        self::assertSame(SocialNetwork::Bluesky, $subscription->getFeed()->getNetwork());

        $this->recorder()->recordCompletedDays();

        self::assertSame(
            ['2026-10-19', '2026-10-20', '2026-10-21', '2026-10-22', '2026-10-23', '2026-10-24'],
            $this->recordedDays($subscription),
        );
    }

    public function testAStoredDayIsNeverRewritten(): void
    {
        $subscription = $this->subscriptionOfNewUser('stored@example.com', '2026-10-20 00:00:00');
        $this->entityManager->persist(new SubscriptionDay($subscription, UtcDay::start('2026-10-23'), 42, 7));
        $this->arrival($subscription->getFeed(), 'live', '2026-10-23 10:00:00');
        $this->entityManager->flush();

        $this->recorder()->recordCompletedDays();
        $secondRun = $this->recorder()->recordCompletedDays();

        self::assertSame(0, $secondRun);
        $subscriptionId = $subscription->requireId();
        $stored = $this->storedDays()->since([$subscriptionId], '2026-10-23');
        self::assertSame(42, $stored->findDayCount($subscriptionId, '2026-10-23')->arrived);
    }

    public function testOnlyTheDaysNotYetStoredAreWrittenAndAFullyStoredSubscriptionKeepsItsRows(): void
    {
        $complete = $this->subscriptionOfNewUser('complete@example.com', '2026-10-23 00:00:00');
        $this->entityManager->persist(new SubscriptionDay($complete, UtcDay::start('2026-10-23'), 5, 0));
        $this->entityManager->persist(new SubscriptionDay($complete, UtcDay::start('2026-10-24'), 6, 0));
        $fresh = $this->subscribe(
            new User('fresh-subscriber@example.com', new \DateTimeImmutable('2026-01-01 00:00:00')),
            $complete->getFeed(),
            '2026-10-23 00:00:00',
        );
        $this->arrival($complete->getFeed(), 'shared', '2026-10-24 10:00:00');
        $this->entityManager->flush();

        $written = $this->recorder()->recordCompletedDays();

        self::assertSame(2, $written);
        self::assertSame(['2026-10-23', '2026-10-24'], $this->recordedDays($fresh));
        $stored = $this->storedDays()->since([$complete->requireId()], '2026-10-23');
        self::assertSame(6, $stored->findDayCount($complete->requireId(), '2026-10-24')->arrived);
    }

    public function testAFirstRunBackfillIsWrittenInFlushedChunksAndLeavesNoDayManaged(): void
    {
        for ($index = 0; $index < 18; ++$index) {
            $this->subscriptionOfNewUser('chunk-' . $index . '@example.com', '2026-01-01 00:00:00');
        }
        $this->entityManager->flush();

        $written = $this->recorder()->recordCompletedDays();

        self::assertSame(18 * 29, $written);
        $this->assertNoneManaged(SubscriptionDay::class);
        self::assertCount(18 * 29, $this->storedDays()->findAll());
    }

    public function testSubscriptionsMissingDifferentDaysGetEachDayCountedLive(): void
    {
        $sharedFeed = new Feed('https://example.com/shared-history.xml');
        $caughtUp = $this->subscribe(
            new User('caught-up@example.com', new \DateTimeImmutable('2026-01-01 00:00:00')),
            $sharedFeed,
            '2026-09-01 00:00:00',
        );
        $this->storeEveryCompletedDayBut($caughtUp, '2026-10-24');
        $newcomer = $this->subscribe(
            new User('newcomer@example.com', new \DateTimeImmutable('2026-01-01 00:00:00')),
            $sharedFeed,
            '2026-10-20 08:00:00',
        );
        $gapped = $this->subscriptionOfNewUser('gapped@example.com', '2026-09-01 00:00:00');
        $this->storeEveryCompletedDayBut($gapped, '2026-10-12', '2026-10-13');
        $social = $this->subscriptionOfNewUser(
            'social-history@example.com',
            '2026-09-01 00:00:00',
            'https://bsky.app/profile/history.bsky.social/rss',
        );
        $this->arrival($sharedFeed, 'shared-subscribe-day', '2026-10-20 09:00:00');
        $opened = $this->arrival($sharedFeed, 'shared-a', '2026-10-21 09:00:00');
        $this->arrival($sharedFeed, 'shared-b', '2026-10-21 10:00:00');
        foreach (['c', 'd', 'e'] as $guid) {
            $this->arrival($sharedFeed, 'shared-' . $guid, '2026-10-24 09:00:00');
        }
        $this->arrival($gapped->getFeed(), 'gap-a', '2026-10-12 09:00:00');
        $this->arrival($gapped->getFeed(), 'gap-b', '2026-10-12 10:00:00');
        $this->arrival($gapped->getFeed(), 'gap-c', '2026-10-13 09:00:00');
        $this->arrival($social->getFeed(), 'social-a', '2026-10-19 09:00:00');
        $this->arrival($social->getFeed(), 'social-b', '2026-10-24 09:00:00');
        $state = new EntryState($newcomer->getUser(), $opened);
        $state->markViewed(new \DateTimeImmutable('2026-10-22 11:00:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        $written = $this->recorder()->recordCompletedDays();

        self::assertSame(14, $written);
        self::assertSame([3, 0], $this->recordedCounts($caughtUp)['2026-10-24']);
        self::assertSame(
            [
                '2026-10-20' => [0, 0],
                '2026-10-21' => [2, 0],
                '2026-10-22' => [0, 1],
                '2026-10-23' => [0, 0],
                '2026-10-24' => [3, 0],
            ],
            $this->recordedCounts($newcomer),
        );
        $gappedCounts = $this->recordedCounts($gapped);
        self::assertSame([[2, 0], [1, 0], [9, 9]], [
            $gappedCounts['2026-10-12'],
            $gappedCounts['2026-10-13'],
            $gappedCounts['2026-10-14'],
        ]);
        self::assertSame(
            [
                '2026-10-19' => [1, 0],
                '2026-10-20' => [0, 0],
                '2026-10-21' => [0, 0],
                '2026-10-22' => [0, 0],
                '2026-10-23' => [0, 0],
                '2026-10-24' => [1, 0],
            ],
            $this->recordedCounts($social),
        );
    }
}
