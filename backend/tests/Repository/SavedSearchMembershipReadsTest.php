<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchEntry;
use App\Entity\Subscription;
use App\Entity\User;
use App\Pagination\EntryCursor;
use App\Repository\EntryListPage;
use App\Repository\EntryListRow;
use App\Repository\SavedSearchEntryRepository;
use App\Repository\SavedSearchListQuery;
use App\Tests\DbTestCase;
use App\Tests\Support\QueryRecorder;

/**
 * Every saved-search read over the membership table: the list, the badge ids, the mark-read set, the digest window
 * and the per-card badge.
 */
final class SavedSearchMembershipReadsTest extends DbTestCase
{
    private User $user;
    private User $stranger;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('reader@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->stranger = new User('stranger@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($this->user);
        $this->entityManager->persist($this->stranger);
        $this->feed = new Feed('https://example.com/feed.xml');
        $this->feed->setTitle('Example');
        $this->entityManager->persist($this->feed);
        $this->entityManager->persist(
            new Subscription($this->user, $this->feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );
        $this->entityManager->flush();
    }

    public function testTheListShowsMembersNewestFirstAndAnEntryInTwoSearchesOnce(): void
    {
        $climate = $this->search('climate');
        $rocket = $this->search('rocket');
        $both = $this->entry('a', '2026-07-10T00:00:00Z');
        $onlyRocket = $this->entry('b', '2026-07-09T00:00:00Z');
        $this->entry('c', '2026-07-08T00:00:00Z');
        $this->member($climate, $both);
        $this->member($rocket, $both);
        $this->member($rocket, $onlyRocket);

        $rows = $this->repository()->listMembers($this->query([$climate, $rocket]));

        self::assertSame([$both->getId(), $onlyRocket->getId()], $this->ids($rows));
    }

    public function testOnlyUnreadReturnsTheNewestUnreadRowsWhenTheNewestMembersAreRead(): void
    {
        $climate = $this->search('climate');
        $newestRead = $this->entry('a', '2026-07-10T00:00:00Z');
        $secondRead = $this->entry('b', '2026-07-09T00:00:00Z');
        $olderUnread = $this->entry('c', '2026-07-08T00:00:00Z');
        foreach ([$newestRead, $secondRead, $olderUnread] as $entry) {
            $this->member($climate, $entry);
        }
        $this->hide($newestRead);
        $this->hide($secondRead);

        $rows = $this->repository()->listMembers($this->query([$climate], onlyUnread: true, limit: 2));

        self::assertSame([$olderUnread->getId()], $this->ids($rows));
    }

    public function testTheCursorWalksTheStreamAcrossAPageBoundary(): void
    {
        $climate = $this->search('climate');
        $first = $this->entry('a', '2026-07-10T00:00:00Z');
        $second = $this->entry('b', '2026-07-09T00:00:00Z');
        $third = $this->entry('c', '2026-07-08T00:00:00Z');
        foreach ([$first, $second, $third] as $entry) {
            $this->member($climate, $entry);
        }

        $page = $this->repository()->listMembers($this->query([$climate], limit: 2));
        self::assertSame([$first->getId(), $second->getId()], $this->ids($page));

        $next = $this->repository()->listMembers($this->query(
            [$climate],
            limit: 2,
            cursor: new EntryCursor($second->getEffectiveDate(), $second->requireId()),
        ));
        self::assertSame([$third->getId()], $this->ids($next));
    }

    public function testAMemberOfAnUnsubscribedFeedIsNotListed(): void
    {
        $climate = $this->search('climate');
        $otherFeed = new Feed('https://elsewhere.example.com/feed.xml');
        $this->entityManager->persist($otherFeed);
        $this->entityManager->flush();
        $foreign = $this->entry('a', '2026-07-10T00:00:00Z', $otherFeed);
        $this->member($climate, $foreign);

        self::assertSame([], $this->repository()->listMembers($this->query([$climate])));
    }

    public function testAForeignSearchIdYieldsNothing(): void
    {
        $theirs = new SavedSearch($this->stranger, 'climate', false);
        $this->entityManager->persist($theirs);
        $this->entityManager->flush();
        $entry = $this->entry('a', '2026-07-10T00:00:00Z');
        $this->member($theirs, $entry);

        self::assertSame([], $this->repository()->listMembers($this->query([$theirs])));
        self::assertSame([$theirs->requireId() => []], $this->repository()->unreadMemberIdsBySavedSearch(
            $this->user->requireId(),
            [$theirs->requireId()],
        ));
    }

    public function testNoSearchIdsListsNothing(): void
    {
        self::assertSame([], $this->repository()->listMembers($this->query([])));
    }

    public function testDuplicateCopiesCollapseToTheLowestIdInTheList(): void
    {
        $climate = $this->search('climate');
        $original = $this->entry('a', '2026-07-10T00:00:00Z', urlHash: 'same');
        $copy = $this->entry('b', '2026-07-10T00:00:00Z', urlHash: 'same');
        $this->member($climate, $original);
        $this->member($climate, $copy);

        $rows = $this->repository()->listMembers($this->query([$climate]));

        self::assertSame([$original->getId()], $this->ids($rows));
    }

    public function testBadgeIdsGroupUnreadMembersBySearchWithEveryRequestedKeyPresent(): void
    {
        $climate = $this->search('climate');
        $rocket = $this->search('rocket');
        $empty = $this->search('zebra');
        $unread = $this->entry('a', '2026-07-10T00:00:00Z');
        $read = $this->entry('b', '2026-07-09T00:00:00Z');
        $this->member($climate, $unread);
        $this->member($climate, $read);
        $this->member($rocket, $unread);
        $this->hide($read);

        $ids = $this->repository()->unreadMemberIdsBySavedSearch(
            $this->user->requireId(),
            [$climate->requireId(), $rocket->requireId(), $empty->requireId()],
        );

        self::assertSame([
            $climate->requireId() => [$unread->getId()],
            $rocket->requireId() => [$unread->getId()],
            $empty->requireId() => [],
        ], $ids);
    }

    public function testBadgeIdsCollapseDuplicateCopiesToTheLowestId(): void
    {
        $climate = $this->search('climate');
        $original = $this->entry('a', '2026-07-10T00:00:00Z', urlHash: 'same');
        $copy = $this->entry('b', '2026-07-10T00:00:00Z', urlHash: 'same');
        $this->member($climate, $original);
        $this->member($climate, $copy);

        $ids = $this->repository()->unreadMemberIdsBySavedSearch($this->user->requireId(), [$climate->requireId()]);

        self::assertSame([$climate->requireId() => [$original->getId()]], $ids);
    }

    public function testBadgeIdsEqualTheUnreadListForTheSameFixture(): void
    {
        $climate = $this->search('climate');
        $newestRead = $this->entry('a', '2026-07-10T00:00:00Z');
        $older = $this->entry('b', '2026-07-09T00:00:00Z');
        $oldest = $this->entry('c', '2026-07-08T00:00:00Z');
        foreach ([$newestRead, $older, $oldest] as $entry) {
            $this->member($climate, $entry);
        }
        $this->hide($newestRead);

        $badge = $this->repository()->unreadMemberIdsBySavedSearch($this->user->requireId(), [$climate->requireId()]);
        $list = $this->repository()->listMembers($this->query([$climate], onlyUnread: true));

        self::assertCount(\count($badge[$climate->requireId()]), $list);
        self::assertEqualsCanonicalizing($badge[$climate->requireId()], $this->ids($list));
    }

    public function testMemberCountsCountReadAndUnreadMembersWithEveryRequestedKeyPresent(): void
    {
        $climate = $this->search('climate');
        $rocket = $this->search('rocket');
        $empty = $this->search('zebra');
        $unread = $this->entry('a', '2026-07-10T00:00:00Z');
        $read = $this->entry('b', '2026-07-09T00:00:00Z');
        $this->member($climate, $unread);
        $this->member($climate, $read);
        $this->member($rocket, $unread);
        $this->hide($read);

        $counts = $this->repository()->memberCountsBySavedSearch(
            $this->user->requireId(),
            [$climate->requireId(), $rocket->requireId(), $empty->requireId()],
        );

        self::assertSame([
            $climate->requireId() => 2,
            $rocket->requireId() => 1,
            $empty->requireId() => 0,
        ], $counts);
    }

    public function testMemberCountsQueryDrivesFromTheSearchThenItsMembershipsThenTheEntry(): void
    {
        $climate = $this->search('climate');
        /** @var QueryRecorder $recorder */
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        $recorder->reset();

        $this->repository()->memberCountsBySavedSearch($this->user->requireId(), [$climate->requireId()]);

        $hinted = array_values(array_filter(
            $recorder->queries(),
            static fn (string $sql): bool => preg_match(
                '#^SELECT /\*\+ JOIN_PREFIX\((\w+), (\w+), (\w+)\) \*/ .* FROM saved_search_entry \\2 '
                . 'INNER JOIN saved_search \\1 .* INNER JOIN entry \\3 #',
                $sql,
            ) === 1,
        ));
        self::assertCount(1, $hinted);
    }

    public function testTheListSkipsTheFeedRootWalk(): void
    {
        $climate = $this->search('climate');
        $this->recorder()->reset();

        $this->repository()->listMembers($this->query([$climate]));

        $this->assertOneStatementSkipsTheFeedRootWalk();
    }

    public function testTheBadgeIdsSkipTheFeedRootWalk(): void
    {
        $climate = $this->search('climate');
        $this->recorder()->reset();

        $this->repository()->unreadMemberIdsBySavedSearch($this->user->requireId(), [$climate->requireId()]);

        $this->assertOneStatementSkipsTheFeedRootWalk();
    }

    public function testTheMarkReadSetSkipsTheFeedRootWalk(): void
    {
        $climate = $this->search('climate');
        $this->recorder()->reset();

        $this->repository()->unreadMemberIdsUpTo(
            $this->user->requireId(),
            [$climate->requireId()],
            new \DateTimeImmutable('2026-07-09T00:00:00Z'),
        );

        $this->assertOneStatementSkipsTheFeedRootWalk();
    }

    public function testTheDigestWindowSkipsTheFeedRootWalk(): void
    {
        $climate = $this->search('climate');
        $this->recorder()->reset();

        $this->repository()->unreadMemberIdsForUserSince(
            $this->user->requireId(),
            $climate->requireId(),
            new \DateTimeImmutable('2026-07-08T00:00:00Z'),
        );

        $this->assertOneStatementSkipsTheFeedRootWalk();
    }

    public function testMemberCountsIgnoreAnotherUsersSearches(): void
    {
        $theirs = new SavedSearch($this->stranger, 'climate', false);
        $this->entityManager->persist($theirs);
        $this->entityManager->flush();
        $this->member($theirs, $this->entry('a', '2026-07-10T00:00:00Z'));

        $counts = $this->repository()->memberCountsBySavedSearch($this->user->requireId(), [$theirs->requireId()]);

        self::assertSame([$theirs->requireId() => 0], $counts);
    }

    public function testMemberCountsAreNotMultipliedByAnotherUsersSubscriptionToTheSameFeed(): void
    {
        $climate = $this->search('climate');
        $this->entityManager->persist(
            new Subscription($this->stranger, $this->feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );
        $this->entityManager->flush();
        $this->member($climate, $this->entry('a', '2026-07-10T00:00:00Z'));

        $counts = $this->repository()->memberCountsBySavedSearch($this->user->requireId(), [$climate->requireId()]);

        self::assertSame([$climate->requireId() => 1], $counts);
    }

    public function testMemberCountsExcludeAMemberWhoseFeedTheUserDoesNotSubscribeTo(): void
    {
        $climate = $this->search('climate');
        $otherFeed = new Feed('https://elsewhere.example.com/feed.xml');
        $this->entityManager->persist($otherFeed);
        $this->entityManager->flush();
        $this->member($climate, $this->entry('a', '2026-07-10T00:00:00Z', $otherFeed));

        $counts = $this->repository()->memberCountsBySavedSearch($this->user->requireId(), [$climate->requireId()]);

        self::assertSame([$climate->requireId() => 0], $counts);
    }

    public function testTheMarkReadSetHonoursUntil(): void
    {
        $climate = $this->search('climate');
        $newer = $this->entry('a', '2026-07-10T00:00:00Z');
        $older = $this->entry('b', '2026-07-08T00:00:00Z');
        $this->member($climate, $newer);
        $this->member($climate, $older);

        $ids = $this->repository()->unreadMemberIdsUpTo(
            $this->user->requireId(),
            [$climate->requireId()],
            new \DateTimeImmutable('2026-07-09T00:00:00Z'),
        );

        self::assertSame([$older->getId()], $ids);
    }

    public function testTheDigestWindowIsUnreadMembersNewerThanSinceNewestFirst(): void
    {
        $climate = $this->search('climate');
        $newest = $this->entry('a', '2026-07-10T00:00:00Z');
        $inWindow = $this->entry('b', '2026-07-09T00:00:00Z');
        $tooOld = $this->entry('c', '2026-07-05T00:00:00Z');
        $readInWindow = $this->entry('d', '2026-07-09T12:00:00Z');
        foreach ([$newest, $inWindow, $tooOld, $readInWindow] as $entry) {
            $this->member($climate, $entry);
        }
        $this->hide($readInWindow);

        $ids = $this->repository()->unreadMemberIdsForUserSince(
            $this->user->requireId(),
            $climate->requireId(),
            new \DateTimeImmutable('2026-07-08T00:00:00Z'),
        );

        self::assertSame([$newest->getId(), $inWindow->getId()], $ids);
    }

    public function testFindsTheReadersMatchesWhenReaderAndSearchIdsDiffer(): void
    {
        $this->search('decoy');
        $climate = $this->search('climate');
        $entry = $this->entry('z', '2026-07-10T00:00:00Z');
        $this->member($climate, $entry);
        self::assertNotSame($this->user->requireId(), $climate->requireId(), 'Equal ids would hide a swap.');

        $ids = $this->repository()->unreadMemberIdsForUserSince(
            $this->user->requireId(),
            $climate->requireId(),
            new \DateTimeImmutable('2026-07-08T00:00:00Z'),
        );

        self::assertSame([$entry->getId()], $ids);
    }

    /** @param list<SavedSearch> $searches */
    private function query(
        array $searches,
        bool $onlyUnread = false,
        int $limit = 50,
        ?EntryCursor $cursor = null,
    ): SavedSearchListQuery {
        return new SavedSearchListQuery(
            userId: $this->user->requireId(),
            savedSearchIds: array_map(
                static fn (SavedSearch $savedSearch): int => $savedSearch->requireId(),
                $searches,
            ),
            page: new EntryListPage($cursor, $limit, onlyUnread: $onlyUnread),
        );
    }

    private function search(string $term): SavedSearch
    {
        $search = new SavedSearch($this->user, $term, false);
        $this->entityManager->persist($search);
        $this->entityManager->flush();

        return $search;
    }

    private function entry(string $guid, string $effectiveDate, ?Feed $feed = null, ?string $urlHash = null): Entry
    {
        $entry = new Entry(
            $feed ?? $this->feed,
            $guid,
            'https://example.com/' . $guid,
            'Title ' . $guid,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable($effectiveDate),
            $urlHash,
        );
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function member(SavedSearch $search, Entry $entry): void
    {
        $this->entityManager->persist(
            new SavedSearchEntry($search, $entry, new \DateTimeImmutable('2026-09-22T10:00:00')),
        );
        $this->entityManager->flush();
    }

    private function hide(Entry $entry): void
    {
        $state = new EntryState($this->user, $entry);
        $state->hide(new \DateTimeImmutable('2026-07-11T00:00:00Z'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();
    }

    /**
     * @param list<EntryListRow> $rows
     *
     * @return list<int|null>
     */
    private function ids(array $rows): array
    {
        return array_map(static fn (EntryListRow $row): ?int => $row->entry->getId(), $rows);
    }

    private function recorder(): QueryRecorder
    {
        /** @var QueryRecorder $recorder */
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);

        return $recorder;
    }

    private function assertOneStatementSkipsTheFeedRootWalk(): void
    {
        $hinted = array_values(array_filter(
            $this->recorder()->queries(),
            static fn (string $sql): bool => preg_match(
                '#^SELECT /\*\+ NO_INDEX\((\w+) idx_entry_feed_root\) \*/ .* FROM entry \1 #',
                $sql,
            ) === 1,
        ));
        self::assertCount(1, $hinted);
    }

    private function repository(): SavedSearchEntryRepository
    {
        $repository = self::getContainer()->get(SavedSearchEntryRepository::class);
        self::assertInstanceOf(SavedSearchEntryRepository::class, $repository);

        return $repository;
    }
}
