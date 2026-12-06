<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\User;
use App\Enum\SourceFormat;
use App\Repository\SubscriptionActivityRepository;
use App\Service\Library\SubscriptionHistory\Model\TrackedSubscriptionModel;
use App\Tests\DbTestCase;
use App\Tests\Support\SubscriptionHistoryFixtures;

final class SubscriptionActivityRepositoryTest extends DbTestCase
{
    use SubscriptionHistoryFixtures;

    private function repository(): SubscriptionActivityRepository
    {
        return new SubscriptionActivityRepository($this->entityManager);
    }

    private function user(string $email): User
    {
        $user = new User($email, new \DateTimeImmutable('2026-09-01 00:00:00'));
        $this->entityManager->persist($user);

        return $user;
    }

    private function feed(string $url): Feed
    {
        $feed = new Feed($url);
        $this->entityManager->persist($feed);

        return $feed;
    }

    private function view(User $user, Entry $entry, string $viewedAt): void
    {
        $state = new EntryState($user, $entry);
        $state->markViewed(new \DateTimeImmutable($viewedAt));
        $this->entityManager->persist($state);
    }

    /**
     * @param list<array{day: string, count: int}> $rows
     *
     * @return array<string, int>
     */
    private function byDay(array $rows): array
    {
        $counts = array_column($rows, 'count', 'day');
        ksort($counts);

        return $counts;
    }

    /**
     * @template Row of array{day: string, count: int}
     *
     * @param list<Row> $rows
     *
     * @return list<Row>
     */
    private static function rowsFor(array $rows, string $idKey, int $id): array
    {
        return array_values(array_filter($rows, static fn (array $row): bool => $row[$idKey] === $id));
    }

    public function testTracksEverySubscriptionButListsOnlyTheUsersPlainOnesForTheAboutPage(): void
    {
        $user = $this->user('tracked@example.com');
        $social = $this->feed('https://bsky.app/profile/alice.bsky.social/rss');
        $plain = $this->subscribe($user, $this->feed('https://example.com/a.xml'), '2026-10-03 23:59:00');
        $timeline = $this->subscribe($user, $social, '2026-10-04 00:00:00');
        $this->subscribe(
            $this->user('someone@example.com'),
            $this->feed('https://example.com/b.xml'),
            '2026-10-05 08:00:00',
        );
        $this->entityManager->flush();

        $all = $this->repository()->trackedSubscriptions();
        usort($all, static fn ($left, $right): int => $left->subscriptionId <=> $right->subscriptionId);

        self::assertEquals(
            [new TrackedSubscriptionModel($plain->requireId(), $plain->getFeed()->requireId(), '2026-10-03', false)],
            $this->repository()->findPlainSubscriptions($user->requireId()),
        );
        self::assertCount(3, $all);
        self::assertEquals(
            new TrackedSubscriptionModel($timeline->requireId(), $social->requireId(), '2026-10-04', true),
            $all[1],
        );
    }

    public function testASavedFeedIsNotTracked(): void
    {
        $user = $this->user('saver@example.com');
        $saved = $this->feed('saved:1');
        $saved->setSourceFormat(SourceFormat::SAVED);
        $this->subscribe($user, $saved, '2026-10-03 00:00:00');
        $plain = $this->subscribe($user, $this->feed('https://example.com/plain.xml'), '2026-10-03 00:00:00');
        $this->entityManager->flush();

        self::assertSame(
            [$plain->requireId()],
            TrackedSubscriptionModel::collectIds($this->repository()->findPlainSubscriptions($user->requireId())),
        );
        self::assertSame(
            [$plain->requireId()],
            TrackedSubscriptionModel::collectIds($this->repository()->trackedSubscriptions()),
        );
    }

    public function testArrivalsAreCountedPerFeedAndUtcDayFromTheBound(): void
    {
        $feed = $this->feed('https://example.com/shared.xml');
        $other = $this->feed('https://example.com/other.xml');
        $this->subscribe($this->user('one@example.com'), $feed, '2026-10-01 00:00:00');
        $this->subscribe($this->user('two@example.com'), $feed, '2026-10-01 00:00:00');
        $this->arrival($feed, 'before-bound', '2026-10-09 23:59:59');
        $atBound = $this->arrival($feed, 'at-bound', '2026-10-10 00:00:00');
        $this->arrival($feed, 'late-evening', '2026-10-10 23:59:59');
        $this->arrival($feed, 'reply', '2026-10-10 12:00:00')->setParent($atBound);
        $this->arrival($feed, 'next-day', '2026-10-11 00:00:00');
        $this->arrival($other, 'elsewhere', '2026-10-10 12:00:00');
        $this->entityManager->flush();

        $rows = $this->repository()->arrivalCountsSince([$feed->requireId() => '2026-10-10']);

        self::assertSame([$feed->requireId()], array_values(array_unique(array_column($rows, 'feedId'))));
        self::assertSame(['2026-10-10' => 2, '2026-10-11' => 1], $this->byDay($rows));
    }

    public function testReadsAreTheOwnersOpensOfThatFeedPerUtcDayFromTheBound(): void
    {
        $owner = $this->user('owner@example.com');
        $stranger = $this->user('stranger@example.com');
        $feed = $this->feed('https://example.com/read.xml');
        $mine = $this->subscribe($owner, $feed, '2026-10-01 00:00:00');
        $this->subscribe($stranger, $feed, '2026-10-01 00:00:00');
        $this->view($owner, $this->arrival($feed, 'before-bound', '2026-10-01 00:00:00'), '2026-10-09 23:59:59');
        $morning = $this->arrival($feed, 'morning', '2026-10-01 00:00:00');
        $this->view($owner, $morning, '2026-10-11 09:00:00');
        $this->view($owner, $this->arrival($feed, 'evening', '2026-10-01 00:00:00'), '2026-10-11 23:59:59');
        $this->view($owner, $this->arrival($feed, 'next-day', '2026-10-01 00:00:00'), '2026-10-12 00:00:00');
        $this->view($stranger, $this->arrival($feed, 'theirs', '2026-10-01 00:00:00'), '2026-10-11 10:00:00');
        $reply = $this->arrival($feed, 'reply', '2026-10-01 00:00:00');
        $reply->setParent($morning);
        $this->view($owner, $reply, '2026-10-11 10:00:00');
        $hiddenOnly = new EntryState($owner, $this->arrival($feed, 'hidden-only', '2026-10-01 00:00:00'));
        $hiddenOnly->hide(new \DateTimeImmutable('2026-10-11 11:00:00'));
        $this->entityManager->persist($hiddenOnly);
        $this->entityManager->flush();

        $rows = $this->repository()->readCountsSince([$mine->requireId() => '2026-10-10']);

        self::assertSame([$mine->requireId()], array_values(array_unique(array_column($rows, 'subscriptionId'))));
        self::assertSame(['2026-10-11' => 2, '2026-10-12' => 1], $this->byDay($rows));
    }

    public function testNoIdsQueriesNothing(): void
    {
        self::assertSame([], $this->repository()->arrivalCountsSince([]));
        self::assertSame([], $this->repository()->readCountsSince([]));
    }

    public function testEachIdIsCountedFromItsOwnDayInOneStatement(): void
    {
        $owner = $this->user('windows@example.com');
        $early = $this->feed('https://example.com/early.xml');
        $late = $this->feed('https://example.com/late.xml');
        $earlySubscription = $this->subscribe($owner, $early, '2026-10-01 00:00:00');
        $lateSubscription = $this->subscribe($owner, $late, '2026-10-01 00:00:00');
        foreach ([$early, $late] as $feed) {
            foreach (['2026-10-09', '2026-10-11'] as $day) {
                $entry = $this->arrival($feed, $feed->getUrl() . $day, $day . ' 12:00:00');
                $this->view($owner, $entry, $day . ' 13:00:00');
            }
        }
        $this->entityManager->flush();

        $arrivals = $this->repository()->arrivalCountsSince([
            $early->requireId() => '2026-10-09',
            $late->requireId() => '2026-10-10',
        ]);
        $reads = $this->repository()->readCountsSince([
            $earlySubscription->requireId() => '2026-10-09',
            $lateSubscription->requireId() => '2026-10-10',
        ]);

        self::assertSame(
            ['2026-10-09' => 1, '2026-10-11' => 1],
            $this->byDay(self::rowsFor($arrivals, 'feedId', $early->requireId())),
        );
        self::assertSame(['2026-10-11' => 1], $this->byDay(self::rowsFor($arrivals, 'feedId', $late->requireId())));
        self::assertSame(
            ['2026-10-09' => 1, '2026-10-11' => 1],
            $this->byDay(self::rowsFor($reads, 'subscriptionId', $earlySubscription->requireId())),
        );
        self::assertSame(
            ['2026-10-11' => 1],
            $this->byDay(self::rowsFor($reads, 'subscriptionId', $lateSubscription->requireId())),
        );
    }
}
