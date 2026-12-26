<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Enum\SocialNetwork;
use App\Repository\EntryStateRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\StateMarks;

final class StateCountsTest extends DbTestCase
{
    use MutesEntries;

    private function repository(): EntryStateRepository
    {
        $repository = $this->entityManager->getRepository(EntryState::class);
        self::assertInstanceOf(EntryStateRepository::class, $repository);

        return $repository;
    }

    private function entry(Feed $feed, string $guid): Entry
    {
        $createdAt = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $entry = new Entry($feed, $guid, null, $guid, $createdAt, $createdAt);
        $this->entityManager->persist($entry);

        return $entry;
    }

    public function testCountsFavoriteKeptAndViewedForSubscribedFeeds(): void
    {
        $when = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $user = new User('u@example.com', $when);
        $this->entityManager->persist($user);
        $feed = new Feed('https://example.com/f.xml');
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($user, $feed, $when));

        $favorite = new EntryState($user, $this->entry($feed, 'fav'));
        StateMarks::markFavorite($favorite);
        $this->entityManager->persist($favorite);

        $kept = new EntryState($user, $this->entry($feed, 'kept'));
        StateMarks::markKept($kept);
        $this->entityManager->persist($kept);

        $both = new EntryState($user, $this->entry($feed, 'both'));
        StateMarks::markFavorite($both);
        StateMarks::markKept($both);
        $this->entityManager->persist($both);

        // Opened, so it counts as viewed but neither favourite nor kept.
        $viewed = new EntryState($user, $this->entry($feed, 'viewed'));
        $viewed->markViewed($when);
        $this->entityManager->persist($viewed);

        // Read-only state (a mark-all-read sweep, never opened) contributes to
        // no count — least of all "viewed".
        $read = new EntryState($user, $this->entry($feed, 'read'));
        $read->hide($when);
        $this->entityManager->persist($read);

        $this->entityManager->flush();

        $counts = $this->repository()->stateCountsForUser($user->requireId());
        self::assertSame(2, $counts['favorites']); // fav + both
        self::assertSame(2, $counts['kept']); // kept + both
        self::assertSame(1, $counts['viewed']); // viewed only
    }

    public function testMarkingUnreadDropsAnEntryFromTheViewedCount(): void
    {
        $when = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $user = new User('reader@example.com', $when);
        $this->entityManager->persist($user);
        $feed = new Feed('https://example.com/f.xml');
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($user, $feed, $when));

        $state = new EntryState($user, $this->entry($feed, 'opened'));
        $state->markViewed($when);
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        self::assertSame(1, $this->repository()->stateCountsForUser($user->requireId())['viewed']);

        // Unread clears "opened", so the viewed count falls back to zero.
        $state->markUnread();
        $this->entityManager->flush();

        self::assertSame(0, $this->repository()->stateCountsForUser($user->requireId())['viewed']);
    }

    public function testIgnoresStatesForFeedsTheUserNoLongerSubscribesTo(): void
    {
        $when = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $user = new User('orphan@example.com', $when);
        $this->entityManager->persist($user);

        // A feed the user does NOT subscribe to: a favourite here is orphaned and
        // does not appear in the Favorites list, so it must not be counted either.
        $feed = new Feed('https://example.com/unsub.xml');
        $this->entityManager->persist($feed);
        $orphan = new EntryState($user, $this->entry($feed, 'orphan'));
        StateMarks::markFavorite($orphan);
        StateMarks::markKept($orphan);
        $orphan->markViewed($when);
        $this->entityManager->persist($orphan);
        $this->entityManager->flush();

        $counts = $this->repository()->stateCountsForUser($user->requireId());
        self::assertSame(0, $counts['favorites']);
        self::assertSame(0, $counts['kept']);
        self::assertSame(0, $counts['viewed']);
    }

    public function testCountsAreScopedToTheUser(): void
    {
        $when = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $mine = new User('mine@example.com', $when);
        $other = new User('other@example.com', $when);
        $this->entityManager->persist($mine);
        $this->entityManager->persist($other);
        $feed = new Feed('https://example.com/shared.xml');
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($mine, $feed, $when));
        $this->entityManager->persist(new Subscription($other, $feed, $when));

        $entry = $this->entry($feed, 'shared');
        $theirs = new EntryState($other, $entry);
        StateMarks::markFavorite($theirs);
        $theirs->markViewed($when);
        $this->entityManager->persist($theirs);
        $this->entityManager->flush();

        $counts = $this->repository()->stateCountsForUser($mine->requireId());
        self::assertSame(0, $counts['favorites']);
        self::assertSame(0, $counts['kept']);
        self::assertSame(0, $counts['viewed']);
    }

    public function testAMutedEntryLeavesTheViewedCountUnlessItIsMarked(): void
    {
        $when = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $user = new User('muting-counts@example.com', $when);
        $this->entityManager->persist($user);
        $feed = $this->persistFeed('https://example.com/muted-counts.xml');
        $this->subscribe($user, $feed);
        $rule = $this->persistRule($user, RuleConditionKind::Words, 'sports');
        $view = static function (EntryState $state) use ($when): EntryState {
            $state->markViewed($when);

            return $state;
        };
        $muted = $this->persistEntry($feed, 'muted');
        $favorite = $this->persistEntry($feed, 'muted favorite');
        $kept = $this->persistEntry($feed, 'muted kept');
        $this->persistState($user, $muted, $view);
        $this->persistState(
            $user,
            $favorite,
            static fn (EntryState $state): EntryState => StateMarks::markFavorite($view($state)),
        );
        $this->persistState(
            $user,
            $kept,
            static fn (EntryState $state): EntryState => StateMarks::markKept($view($state)),
        );
        foreach ([$muted, $favorite, $kept] as $entry) {
            $this->muteEntry($user, $entry, $rule);
        }

        self::assertSame(
            ['favorites' => 1, 'kept' => 1, 'viewed' => 2],
            $this->repository()->stateCountsForUser($user->requireId()),
        );
        self::assertSame(
            ['favorites' => 1, 'kept' => 1, 'viewed' => 3],
            $this->repository()->plainFeedStateCountsForUser($user->requireId()),
            'The statistics report what was read, muted or not.',
        );
    }

    public function testThePlainFeedCountsLeaveSocialFeedsOut(): void
    {
        $when = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $user = new User('plain-counts@example.com', $when);
        $this->entityManager->persist($user);
        $plain = new Feed('https://example.com/plain.xml');
        $bluesky = new Feed('https://bsky.app/profile/counted.bsky.social/rss');
        foreach ([$plain, $bluesky] as $feed) {
            $this->entityManager->persist($feed);
            $this->entityManager->persist(new Subscription($user, $feed, $when));
            $state = new EntryState($user, $this->entry($feed, 'opened-favorite-' . $feed->getUrl()));
            $state->markViewed($when);
            StateMarks::markFavorite($state);
            $this->entityManager->persist($state);
        }
        $this->entityManager->flush();
        self::assertSame(SocialNetwork::Bluesky, $bluesky->getNetwork());

        $plainCounts = $this->repository()->plainFeedStateCountsForUser($user->requireId());
        $allCounts = $this->repository()->stateCountsForUser($user->requireId());

        self::assertSame(['favorites' => 1, 'kept' => 0, 'viewed' => 1], $plainCounts);
        self::assertSame(['favorites' => 2, 'kept' => 0, 'viewed' => 2], $allCounts);
    }
}
