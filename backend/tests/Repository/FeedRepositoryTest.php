<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Repository\DueFeedCriteria;
use App\Repository\FeedRepository;
use App\Repository\NetworkScope;
use App\Service\Ingestion\Refresh\Model\RefreshTarget\EveryFeedTargetModel;
use App\Service\Ingestion\Refresh\Model\RefreshTarget\FeedTargetModel;
use App\Service\Ingestion\Refresh\Model\RefreshTarget\NetworkTargetModel;
use App\Tests\DbTestCase;

final class FeedRepositoryTest extends DbTestCase
{
    private FeedRepository $feeds;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        /** @var FeedRepository $feeds */
        $feeds = $this->entityManager->getRepository(Feed::class);
        $this->feeds = $feeds;
        $this->now = new \DateTimeImmutable('2026-07-21 12:00:00');
    }

    private function persistedFeed(Feed $feed, ?\DateTimeImmutable $nextFetchAt): Feed
    {
        if (null !== $nextFetchAt) {
            $feed->scheduleNextFetchAt($nextFetchAt);
        }
        $this->entityManager->persist($feed);

        return $feed;
    }

    private function feed(string $url, ?\DateTimeImmutable $nextFetchAt): Feed
    {
        return $this->persistedFeed(new Feed($url), $nextFetchAt);
    }

    private function goneFeed(string $url, ?\DateTimeImmutable $nextFetchAt): Feed
    {
        $feed = new Feed($url);
        $feed->markGone($this->now->modify('-1 day'), 'HTTP 410 Gone');

        return $this->persistedFeed($feed, $nextFetchAt);
    }

    /**
     * @param list<Feed> $feeds
     *
     * @return list<int|null>
     */
    private function ids(array $feeds): array
    {
        return array_map(static fn (Feed $feed): ?int => $feed->getId(), $feeds);
    }

    private function dueEveryFeed(): DueFeedCriteria
    {
        return new DueFeedCriteria($this->now, new EveryFeedTargetModel());
    }

    public function testFindsDueFeedsOrderedNeverFetchedFirst(): void
    {
        $overdue = $this->feed('https://a.example.com/feed', $this->now->modify('-2 hours'));
        $neverFetched = $this->feed('https://b.example.com/feed', null);
        $this->feed('https://c.example.com/feed', $this->now->modify('+1 hour'));
        $this->goneFeed('https://d.example.com/feed', $this->now->modify('-1 day'));
        $this->entityManager->flush();

        $due = $this->feeds->findDue($this->dueEveryFeed(), 10);

        self::assertSame([$neverFetched->getId(), $overdue->getId()], $this->ids($due));
        self::assertSame(2, $this->feeds->countDue($this->dueEveryFeed()));
    }

    /**
     * The refresh sweep excludes the feeds it already took on, so a feed whose
     * outcome writes no fetch time — a 429 (#290) — still leaves `remaining`
     * and the client's poll loop terminates (#302).
     */
    public function testExcludedFeedsAreNeitherReturnedNorCounted(): void
    {
        $handled = $this->feed('https://a.example.com/feed', $this->now->modify('-2 hours'));
        $untouched = $this->feed('https://b.example.com/feed', $this->now->modify('-1 hour'));
        $this->entityManager->flush();

        $criteria = $this->dueEveryFeed()->excluding([$handled->requireId()]);

        self::assertSame([$untouched->getId()], $this->ids($this->feeds->findDue($criteria, 10)));
        self::assertSame(1, $this->feeds->countDue($criteria));
        // Without the exclusion both are due, so the filter is what moved the count.
        self::assertSame(2, $this->feeds->countDue($this->dueEveryFeed()));
    }

    /**
     * `excluding()` replaces only the exclusion list. A scope it dropped on the
     * way would silently widen a per-user sweep into every user's feeds.
     */
    public function testExcludingKeepsEveryOtherScope(): void
    {
        $original = new DueFeedCriteria(
            $this->now,
            new NetworkTargetModel(NetworkScope::whole(SocialNetwork::Mastodon)),
            userId: 7,
            force: true,
            cooldownCutoff: $this->now->modify('-5 minutes'),
        );

        $narrowed = $original->excluding([42]);

        self::assertSame([42], $narrowed->excludedFeedIds);
        self::assertSame($original->now, $narrowed->now);
        self::assertSame($original->target, $narrowed->target);
        self::assertSame(7, $narrowed->userId);
        self::assertTrue($narrowed->force);
        self::assertEquals($original->cooldownCutoff, $narrowed->cooldownCutoff);
        self::assertSame([], $original->excludedFeedIds);
    }

    public function testOrdersMostOverdueFirst(): void
    {
        $recent = $this->feed('https://a.example.com/feed', $this->now->modify('-10 minutes'));
        $ancient = $this->feed('https://b.example.com/feed', $this->now->modify('-5 days'));
        $middle = $this->feed('https://c.example.com/feed', $this->now->modify('-3 hours'));
        $this->entityManager->flush();

        self::assertSame(
            [$ancient->getId(), $middle->getId(), $recent->getId()],
            $this->ids($this->feeds->findDue($this->dueEveryFeed(), 10)),
        );
    }

    public function testFeedsDueAtTheSameMomentComeLongestUnfetchedFirst(): void
    {
        $dueAt = $this->now->modify('-1 minute');
        $justFetched = $this->feed('https://a.example.com/feed', null);
        $justFetched->recordSuccessfulFetch($this->now->modify('-10 minutes'), 9);
        $longAgo = $this->feed('https://b.example.com/feed', null);
        $longAgo->recordSuccessfulFetch($this->now->modify('-3 hours'), 179);
        $neverFetched = $this->feed('https://c.example.com/feed', $dueAt);
        $this->entityManager->flush();

        self::assertEquals($dueAt, $justFetched->getNextFetchAt());
        self::assertEquals($dueAt, $longAgo->getNextFetchAt());
        self::assertSame(
            [$neverFetched->getId(), $longAgo->getId(), $justFetched->getId()],
            $this->ids($this->feeds->findDue($this->dueEveryFeed(), 50)),
        );
    }

    public function testLimitIsApplied(): void
    {
        $this->feed('https://a.example.com/feed', $this->now->modify('-3 hours'));
        $this->feed('https://b.example.com/feed', $this->now->modify('-2 hours'));
        $this->feed('https://c.example.com/feed', $this->now->modify('-1 hour'));
        $this->entityManager->flush();

        self::assertCount(2, $this->feeds->findDue($this->dueEveryFeed(), 2));
        self::assertSame(3, $this->feeds->countDue($this->dueEveryFeed()));
    }

    public function testForceIgnoresScheduleButHonorsCooldown(): void
    {
        $fresh = $this->feed('https://a.example.com/feed', $this->now->modify('+1 hour'));
        $fresh->recordSuccessfulFetch($this->now->modify('-1 minute'), 60);
        $stale = $this->feed('https://b.example.com/feed', $this->now->modify('+1 hour'));
        $stale->recordSuccessfulFetch($this->now->modify('-10 minutes'), 60);
        $this->entityManager->flush();

        $due = $this->feeds->findDue(
            new DueFeedCriteria(
                $this->now,
                new EveryFeedTargetModel(),
                force: true,
                cooldownCutoff: $this->now->modify('-5 minutes'),
            ),
            10,
        );

        self::assertSame([$stale->getId()], $this->ids($due));
    }

    public function testForceTreatsAFutureLastFetchedAtAsEligible(): void
    {
        // A non-UTC worker stamped future fetch times in #151. A future fetch time is impossible, so the feed is due,
        // not frozen out as "just fetched".
        $future = $this->feed('https://a.example.com/feed', $this->now->modify('+1 hour'));
        $future->recordSuccessfulFetch($this->now->modify('+59 minutes'), 60);
        $this->entityManager->flush();

        $due = $this->feeds->findDue(
            new DueFeedCriteria(
                $this->now,
                new EveryFeedTargetModel(),
                force: true,
                cooldownCutoff: $this->now->modify('-5 minutes'),
            ),
            10,
        );

        self::assertSame([$future->getId()], $this->ids($due));
        self::assertSame(
            1,
            $this->feeds->countDue(new DueFeedCriteria(
                $this->now,
                new EveryFeedTargetModel(),
                force: true,
                cooldownCutoff: $this->now->modify('-5 minutes'),
            )),
        );
    }

    public function testForceStillExcludesGoneFeeds(): void
    {
        $this->goneFeed('https://gone.example.com/feed', null);
        $active = $this->feed('https://ok.example.com/feed', null);
        $this->entityManager->flush();

        $due = $this->feeds->findDue(new DueFeedCriteria($this->now, new EveryFeedTargetModel(), force: true), 10);

        self::assertSame([$active->getId()], $this->ids($due));
    }

    /**
     * Force without a cooldown means exactly that: no fetch-time test at all.
     * A feed fetched one minute ago is still returned — only a cutoff may hold
     * one back, and there is none here.
     */
    public function testForceWithoutACooldownIgnoresTheFetchTime(): void
    {
        $justFetched = $this->feed('https://a.example.com/feed', $this->now->modify('+1 hour'));
        $justFetched->recordSuccessfulFetch($this->now->modify('-1 minute'), 60);
        $this->entityManager->flush();

        $due = $this->feeds->findDue(new DueFeedCriteria($this->now, new EveryFeedTargetModel(), force: true), 10);

        self::assertSame([$justFetched->getId()], $this->ids($due));
    }

    public function testUserScopeOnlyReturnsSubscribedFeeds(): void
    {
        $user = new User('reader@example.com', $this->now);
        $other = new User('other@example.com', $this->now);
        $this->entityManager->persist($user);
        $this->entityManager->persist($other);
        $mine = $this->feed('https://mine.example.com/feed', null);
        $theirs = $this->feed('https://other.example.com/feed', null);
        $this->entityManager->persist(new Subscription($user, $mine, $this->now));
        $this->entityManager->persist(new Subscription($other, $theirs, $this->now));
        $this->entityManager->flush();

        $usersFeeds = new DueFeedCriteria($this->now, new EveryFeedTargetModel(), userId: $user->getId());
        $due = $this->feeds->findDue($usersFeeds, 10);

        self::assertSame([$mine->getId()], $this->ids($due));
        self::assertSame(1, $this->feeds->countDue($usersFeeds));
    }

    public function testFeedScopeIncludesGoneFeeds(): void
    {
        $gone = $this->goneFeed('https://gone.example.com/feed', null);
        // A second due feed, so the assertion below fails if the id filter is
        // dropped rather than passing on a one-row fixture.
        $this->feed('https://ok.example.com/feed', null);
        $this->entityManager->flush();

        $goneFeed = new DueFeedCriteria($this->now, new FeedTargetModel($gone->requireId()), force: true);
        $due = $this->feeds->findDue($goneFeed, 10);

        self::assertSame([$gone->getId()], $this->ids($due));
    }

    public function testNoDueFeedsReturnsEmpty(): void
    {
        $this->feed('https://a.example.com/feed', $this->now->modify('+1 hour'));
        $this->entityManager->flush();

        self::assertSame([], $this->feeds->findDue($this->dueEveryFeed(), 10));
        self::assertSame(0, $this->feeds->countDue($this->dueEveryFeed()));
    }

    public function testTheDueBacklogCountsDueFeedsAndDatesTheMostOverdue(): void
    {
        $this->feed('https://a.test/feed', $this->now->modify('-3 hours'));
        $this->feed('https://b.test/feed', $this->now->modify('-1 hour'));
        $this->feed('https://never.test/feed', null);
        $this->feed('https://later.test/feed', $this->now->modify('+1 hour'));
        $this->goneFeed('https://gone.test/feed', $this->now->modify('-5 hours'));
        $this->entityManager->flush();

        $backlog = $this->feeds->dueBacklog($this->dueEveryFeed());

        self::assertSame(3, $backlog->waiting);
        self::assertSame('2026-07-21 09:00:00', $backlog->oldestQueuedAt?->format('Y-m-d H:i:s'));
    }

    public function testTheDueBacklogCountsWhatCountDueCounts(): void
    {
        $this->feed('https://a.test/feed', $this->now->modify('-3 hours'));
        $this->feed('https://never.test/feed', null);
        $this->entityManager->flush();
        $criteria = $this->dueEveryFeed();

        self::assertSame($this->feeds->countDue($criteria), $this->feeds->dueBacklog($criteria)->waiting);
    }
}
