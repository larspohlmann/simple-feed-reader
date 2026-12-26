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
use App\Service\Library\Search\Model\EntrySearchResultModel;
use App\Service\Library\Search\Model\SearchTermsModel;
use App\Tests\DbTestCase;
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

    private function search(FakeSearchIndexReader $reader, EntrySearchQuery $query): EntrySearchResultModel
    {
        $entryListRepository = self::getContainer()->get(EntryListRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $entryListRepository);

        /** @var FeedRepository $feedRepository */
        $feedRepository = self::getContainer()->get(FeedRepository::class);

        return (new IndexedEntrySearch($reader, $feedRepository, $entryListRepository))->search($query);
    }

    private function searchIds(int ...$entryIds): EntrySearchResultModel
    {
        return $this->search(new FakeSearchIndexReader(entryIds: array_values($entryIds)), new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
            limit: \count($entryIds),
        ));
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
        self::assertNotNull($result->continuationRow);
        self::assertSame(
            'read-older',
            $result->continuationRow->entry->getGuid(),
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

    /** A fully read page shows no row, but the engine may hold older unread matches: resume past the last candidate. */
    public function testAFullyReadPageStillCarriesAContinuationRow(): void
    {
        $read = $this->entry('read');
        $this->markRead($read);

        $reader = new FakeSearchIndexReader(entryIds: [$read->requireId()]);

        $result = $this->search($reader, new EntrySearchQuery(
            userId: $this->user->requireId(),
            terms: SearchTermsModel::fromInput('angular'),
            limit: 1,
            unread: true,
        ));

        self::assertSame([], $result->rows, 'Every candidate on the page was read.');
        self::assertNotNull(
            $result->continuationRow,
            'A fully-read page must still name where to resume, or the list ends early.',
        );
        self::assertSame('read', $result->continuationRow->entry->getGuid());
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
        self::assertSame('newer', $result->continuationRow?->entry->getGuid());
    }

    #[DataProvider('provideOrdersAndTheirLastHit')]
    public function testAPageOfHiddenEntriesResumesPastItsLastHit(ListOrder $order, string $lastHit): void
    {
        $newer = $this->entry('newer', '2026-07-12T00:00:00Z');
        $older = $this->entry('older', '2026-07-10T00:00:00Z');
        $newer->getLocation()->markShort();
        $older->getLocation()->markShort();
        $this->hideShorts($this->user);

        $result = $this->search(
            new FakeSearchIndexReader(entryIds: [$newer->requireId(), $older->requireId()]),
            new EntrySearchQuery(
                userId: $this->user->requireId(),
                terms: SearchTermsModel::fromInput('short'),
                limit: 2,
                order: $order,
            ),
        );

        self::assertSame([], $result->rows);
        self::assertSame(2, $result->matchCount);
        self::assertSame($lastHit, $result->continuationRow?->entry->getGuid());
    }

    /** @return iterable<string, array{ListOrder, string}> */
    public static function provideOrdersAndTheirLastHit(): iterable
    {
        yield 'newest first' => [ListOrder::NewestFirst, 'older'];
        yield 'oldest first' => [ListOrder::OldestFirst, 'newer'];
    }

    public function testAGhostIdDoesNotMoveTheResumePointOfAHiddenPage(): void
    {
        $short = $this->persistShort($this->feed, 'short');
        $this->hideShorts($this->user);

        $result = $this->searchIds($short->requireId(), $short->requireId() + 1_000_000);

        self::assertSame([], $result->rows);
        self::assertSame($short->requireId(), $result->continuationRow?->entry->requireId());
    }

    public function testAPageOfGhostIdsAloneHasNoResumePoint(): void
    {
        $result = $this->searchIds(1_000_000, 1_000_001);

        self::assertSame([], $result->rows);
        self::assertNull($result->continuationRow);
    }

    public function testAnEntryOutsideTheCallersFeedsIsNoResumePoint(): void
    {
        $foreignFeed = new Feed('https://foreign.example.com/feed.xml');
        $this->entityManager->persist($foreignFeed);
        $foreign = $this->persistShort($foreignFeed, 'foreign');
        $this->hideShorts($this->user);

        $result = $this->searchIds($foreign->requireId());

        self::assertSame([], $result->rows);
        self::assertNull($result->continuationRow);
    }

    public function testAPageWithARowLeftResumesPastThatRowAndNotPastTheHiddenOnes(): void
    {
        $visible = $this->entry('visible', '2026-11-30T00:00:00Z');
        $short = $this->persistShort($this->feed, 'short');
        $this->hideShorts($this->user);

        $result = $this->searchIds($visible->requireId(), $short->requireId());

        self::assertSame(['visible'], $this->guids($result));
        self::assertSame('visible', $result->continuationRow?->entry->getGuid());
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
