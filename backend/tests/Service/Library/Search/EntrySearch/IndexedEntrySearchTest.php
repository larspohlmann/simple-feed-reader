<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Search\EntrySearch;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\ListOrder;
use App\Pagination\EntryCursor;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\EntrySearchQuery;
use App\Repository\FeedRepository;
use App\Service\Library\Search\EntrySearch\IndexedEntrySearch;
use App\Service\Library\Search\Index\SearchIndexReader\SearchIndexReaderInterface;
use App\Service\Library\Search\Model\EntrySearchResultModel;
use App\Service\Library\Search\Model\SearchTermsModel;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\FakePagedSearchIndex;
use App\Tests\Service\Library\Search\FakeSearchIndexReader;
use App\Tests\Support\HidesShorts;
use App\Tests\Support\NetworkFeedSubscriptions;
use PHPUnit\Framework\Attributes\DataProvider;

/** What IndexedEntrySearch does with a faked reader; rowsByIdsForUser's own security is EntryRowsByIdsTest's job. */
final class IndexedEntrySearchTest extends DbTestCase
{
    use HidesShorts;

    private User $user;
    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('reader@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($this->user);

        $this->feed = new Feed('https://example.com/feed.xml');
        $this->feed->setTitle('Example');
        $this->entityManager->persist($this->feed);

        $this->entityManager->persist(
            new Subscription($this->user, $this->feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );

        $this->entityManager->flush();
    }

    private function entry(string $guid, string $effectiveDate = '2026-07-10T00:00:00Z'): Entry
    {
        $entry = new Entry(
            $this->feed,
            $guid,
            'https://example.com/' . $guid,
            'Title ' . $guid,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable($effectiveDate),
        );
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function markRead(Entry $entry): void
    {
        $state = new EntryState($this->user, $entry);
        $state->hide(new \DateTimeImmutable('2026-07-01 09:00:00'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();
    }

    /** @return list<string> */
    private function guids(EntrySearchResultModel $result): array
    {
        return array_map(static fn (EntryListRow $row): string => $row->entry->getGuid(), $result->rows);
    }

    private function search(SearchIndexReaderInterface $reader, EntrySearchQuery $query): EntrySearchResultModel
    {
        $entryListRepository = self::getContainer()->get(EntryListRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $entryListRepository);

        /** @var FeedRepository $feedRepository */
        $feedRepository = self::getContainer()->get(FeedRepository::class);

        return (new IndexedEntrySearch($reader, $feedRepository, $entryListRepository))->search($query);
    }

    private function pageQuery(
        int $limit,
        ListOrder $order = ListOrder::NewestFirst,
        ?EntryCursor $cursor = null,
    ): EntrySearchQuery {
        return new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
            cursor: $cursor,
            limit: $limit,
            order: $order,
        );
    }

    private static function buildIndex(Entry ...$newestFirst): FakePagedSearchIndex
    {
        return new FakePagedSearchIndex(array_map(self::buildPosition(...), array_values($newestFirst)));
    }

    private static function buildPosition(Entry $entry): EntryCursor
    {
        return new EntryCursor($entry->getEffectiveDate(), $entry->requireId());
    }

    /** @return list<EntryCursor> newest first, none of them stored */
    private static function buildGhosts(int $count): array
    {
        $at = new \DateTimeImmutable('2026-07-10T00:00:00Z');

        return array_map(
            static fn (int $id): EntryCursor => new EntryCursor($at, $id),
            range(1_000_000 + $count, 1_000_001),
        );
    }

    public function testTheQueryTermsAndLimitReachTheReader(): void
    {
        $reader = new FakeSearchIndexReader();

        $this->search($reader, new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular signals'),
            limit: 10,
        ));

        self::assertNotNull($reader->received);
        self::assertSame(['angular', 'signals'], $reader->received->terms->terms);
        self::assertSame(10, $reader->received->limit);
    }

    public function testTheWholeWordModeReachesTheReaderWithTheTermsItQualifies(): void
    {
        // The terms' mode must reach the engine, not only their words.
        $reader = new FakeSearchIndexReader();

        $this->search($reader, new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular '),
        ));

        self::assertNotNull($reader->received);
        self::assertTrue($reader->received->terms->isWholeWord);
    }

    public function testASubstringSearchReachesTheReaderAsOne(): void
    {
        $reader = new FakeSearchIndexReader();

        $this->search($reader, new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
        ));

        self::assertNotNull($reader->received);
        self::assertFalse($reader->received->terms->isWholeWord);
    }

    public function testTheFeedsTheQueryNamesReachTheReaderInsteadOfEverySubscribedOne(): void
    {
        $named = new NetworkFeedSubscriptions($this->entityManager)
            ->subscribe($this->user, 'https://named.example.com/feed.xml')
            ->getFeed()
            ->requireId();
        $reader = new FakeSearchIndexReader();

        $this->search($reader, new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
            feedIds: [$named],
        ));

        self::assertNotNull($reader->received);
        self::assertSame([$named], $reader->received->feedIds);
    }

    public function testTheCallersSubscribedFeedIdsReachTheReader(): void
    {
        $reader = new FakeSearchIndexReader();
        $feedId = $this->feed->getId();
        self::assertNotNull($feedId);

        $this->search($reader, new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
        ));

        self::assertNotNull($reader->received);
        self::assertSame([$feedId], $reader->received->feedIds);
    }

    public function testTheCursorIsPassedThrough(): void
    {
        $reader = new FakeSearchIndexReader();
        $cursor = new EntryCursor(new \DateTimeImmutable('2026-07-10T00:00:00Z'), 42);

        $this->search($reader, new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
            cursor: $cursor,
        ));

        self::assertNotNull($reader->received);
        self::assertSame($cursor, $reader->received->cursor);
    }

    public function testTheReturnedRowsAreTheHydratedIdsAndCarryTheMatchedWords(): void
    {
        $entry = $this->entry('hit');
        $entryId = $entry->getId();
        self::assertNotNull($entryId);

        $reader = new FakeSearchIndexReader(entryIds: [$entryId], matchedWords: ['angular']);

        $result = $this->search($reader, new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
        ));

        self::assertCount(1, $result->rows);
        self::assertSame('hit', $result->rows[0]->entry->getGuid());
        self::assertSame(['angular'], $result->matchedWords);
    }

    /**
     * A ghost id, which a failed async EntryIndexer::forget() leaves behind, drops from the rows but not from
     * matchCount: EntryPage::withMatchCount() needs the engine's count to keep offering a cursor.
     */
    public function testAGhostIdIsDroppedFromRowsButNotFromTheMatchCount(): void
    {
        $entry = $this->entry('hit');
        $entryId = $entry->getId();
        self::assertNotNull($entryId);
        $ghostId = $entryId + 1_000_000;

        $reader = new FakeSearchIndexReader(entryIds: [$entryId, $ghostId]);

        $result = $this->search($reader, new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
            limit: 2,
        ));

        self::assertCount(1, $result->rows, 'The ghost id must not hydrate into a row.');
        self::assertSame(
            2,
            $result->matchCount,
            'matchCount must stay at the engine count, not fall to the surviving row count.',
        );
    }

    public function testAnUnreadSearchDropsTheReadCandidatesButResumesPastThem(): void
    {
        // A read match in the middle must leave a clean list, and a read last candidate still sets the resume point.
        $readNewer = $this->entry('read-newer', '2026-07-13T00:00:00Z');
        $unread = $this->entry('unread', '2026-07-12T00:00:00Z');
        $readOlder = $this->entry('read-older', '2026-07-11T00:00:00Z');
        $this->markRead($readNewer);
        $this->markRead($readOlder);

        $reader = new FakeSearchIndexReader(entryIds: [
            $readNewer->requireId(),
            $unread->requireId(),
            $readOlder->requireId(),
        ]);

        $result = $this->search($reader, new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
            limit: 3,
            unread: true,
        ));

        self::assertSame(['unread'], $this->guids($result));
        self::assertSame(3, $result->matchCount, 'The engine match count survives the unread filter.');
        self::assertSame(
            $readOlder->requireId(),
            $result->resumeAfter?->id,
            'The page must resume past the last candidate the engine returned, read or not.',
        );
    }

    public function testAPlainSearchKeepsEveryCandidateReadOrNot(): void
    {
        // The unread refinement defaults off: a plain search must return the
        // whole page — the read match included — never quietly filter or
        // truncate it.
        $read = $this->entry('read', '2026-07-12T00:00:00Z');
        $unread = $this->entry('unread', '2026-07-11T00:00:00Z');
        $this->markRead($read);

        $reader = new FakeSearchIndexReader(entryIds: [$read->requireId(), $unread->requireId()]);

        $result = $this->search($reader, new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
        ));

        self::assertSame(['read', 'unread'], $this->guids($result));
    }

    public function testAnOldestFirstPageIsHydratedOldestFirstAndResumesAfterItsNewestRow(): void
    {
        $newer = $this->entry('newer', '2026-07-12T00:00:00Z');
        $olderLowerId = $this->entry('older-lower-id', '2026-07-10T00:00:00Z');
        $olderHigherId = $this->entry('older-higher-id', '2026-07-10T00:00:00Z');
        $reader = new FakeSearchIndexReader(entryIds: [
            $olderHigherId->requireId(),
            $olderLowerId->requireId(),
            $newer->requireId(),
        ]);

        $result = $this->search($reader, new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
            limit: 3,
            order: ListOrder::OldestFirst,
        ));

        self::assertNotNull($reader->received);
        self::assertSame(ListOrder::OldestFirst, $reader->received->order);
        self::assertSame(['older-lower-id', 'older-higher-id', 'newer'], $this->guids($result));
        self::assertSame($newer->requireId(), $result->resumeAfter?->id);
    }

    /** @param list<string> $guidsInOrder */
    #[DataProvider('provideOrders')]
    public function testAPageOfHiddenEntriesIsWalkedPast(ListOrder $order, array $guidsInOrder): void
    {
        $entries = [
            $this->entry('newest', '2026-07-15T00:00:00Z'),
            $this->entry('short-1', '2026-07-14T00:00:00Z'),
            $this->entry('short-2', '2026-07-13T00:00:00Z'),
            $this->entry('oldest', '2026-07-12T00:00:00Z'),
        ];
        $entries[1]->getLocation()->markShort();
        $entries[2]->getLocation()->markShort();
        $this->hideShorts($this->user);
        $index = self::buildIndex(...$entries);

        $first = $this->search($index, $this->pageQuery(1, $order));
        $second = $this->search($index, $this->pageQuery(1, $order, $first->resumeAfter));

        self::assertSame([$guidsInOrder[0]], $this->guids($first));
        self::assertSame([$guidsInOrder[1]], $this->guids($second));
        self::assertCount(4, $index->searches);
        self::assertSame(['page 4'], $second->matchedWords);
        self::assertSame(1, $second->matchCount);
    }

    /** @return iterable<string, array{ListOrder, list<string>}> */
    public static function provideOrders(): iterable
    {
        yield 'newest first' => [ListOrder::NewestFirst, ['newest', 'oldest']];
        yield 'oldest first' => [ListOrder::OldestFirst, ['oldest', 'newest']];
    }

    public function testAnUnreadSearchWalksPastAPageOfReadEntries(): void
    {
        $read = $this->entry('read', '2026-07-12T00:00:00Z');
        $this->markRead($read);
        $unread = $this->entry('unread', '2026-07-11T00:00:00Z');

        $result = $this->search(self::buildIndex($read, $unread), new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
            limit: 1,
            unread: true,
        ));

        self::assertSame(['unread'], $this->guids($result));
        self::assertSame($unread->requireId(), $result->resumeAfter?->id);
    }

    public function testAPageOfGhostIdsIsWalkedPast(): void
    {
        $entry = $this->entry('hit', '2026-07-12T00:00:00Z');
        $ghost = new EntryCursor(new \DateTimeImmutable('2026-07-13T00:00:00Z'), 1_000_000);
        $index = new FakePagedSearchIndex([$ghost, self::buildPosition($entry)]);

        self::assertSame(['hit'], $this->guids($this->search($index, $this->pageQuery(1))));
    }

    public function testAnEntryOutsideTheCallersFeedsIsWalkedPastAndNeverShown(): void
    {
        $foreignFeed = new Feed('https://foreign.example.com/feed.xml');
        $this->entityManager->persist($foreignFeed);
        $foreign = $this->persistShort($foreignFeed, 'foreign');
        $own = $this->entry('own', '2026-07-12T00:00:00Z');

        $result = $this->search(self::buildIndex($foreign, $own), $this->pageQuery(1));

        self::assertSame(['own'], $this->guids($result));
    }

    public function testTheWalkEndsAtAPageTheEngineCouldNotFill(): void
    {
        $index = new FakePagedSearchIndex(self::buildGhosts(3));

        $result = $this->search($index, $this->pageQuery(2));

        self::assertSame([], $result->rows);
        self::assertSame(1, $result->matchCount, 'Below the limit, so the page ends the list.');
        self::assertCount(2, $index->searches);
    }

    public function testTheWalkStopsAfterTenEnginePagesAndNamesWhereToGoOn(): void
    {
        $ghosts = self::buildGhosts(25);
        $index = new FakePagedSearchIndex($ghosts);

        $result = $this->search($index, $this->pageQuery(2));

        self::assertSame([], $result->rows);
        self::assertCount(10, $index->searches);
        self::assertSame(2, $result->matchCount);
        self::assertSame($ghosts[19], $result->resumeAfter);
    }

    public function testAPageWithARowLeftResumesPastThatRowAndAsksTheEngineOnce(): void
    {
        $visible = $this->entry('visible', '2026-11-30T00:00:00Z');
        $short = $this->persistShort($this->feed, 'short');
        $this->hideShorts($this->user);
        $index = self::buildIndex($visible, $short);

        $result = $this->search($index, $this->pageQuery(2));

        self::assertSame(['visible'], $this->guids($result));
        self::assertEquals(self::buildPosition($visible), $result->resumeAfter);
        self::assertCount(1, $index->searches);
    }

    public function testAUserWithNoSubscriptionsReturnsEmptyWithoutAskingTheEngine(): void
    {
        $lonelyUser = new User('lonely@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($lonelyUser);
        $this->entityManager->flush();

        $reader = new FakeSearchIndexReader();

        $result = $this->search($reader, new EntrySearchQuery(
            userId: $lonelyUser->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
        ));

        self::assertSame([], $result->rows);
        self::assertSame([], $result->matchedWords);
        self::assertNull($reader->received);
    }
}
