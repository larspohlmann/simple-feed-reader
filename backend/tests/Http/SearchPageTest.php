<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Http\SearchPage;
use App\Pagination\EntryCursor;
use App\Repository\EntryListRow;
use App\Repository\EntryListRowMarks;
use App\Repository\EntryListRowSubscription;
use App\Service\Library\Search\Model\EntrySearchResultModel;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\JsonMappers;
use PHPUnit\Framework\TestCase;

/**
 * The paging rules themselves belong to EntryPage and are tested there; this
 * covers only what search adds on top of them.
 */
final class SearchPageTest extends TestCase
{
    use AssignsEntityIds;

    public function testAnEmptyResultCarriesNoEntriesAndNoMatchedWords(): void
    {
        $page = JsonMappers::searchPage()->from(EntrySearchResultModel::rowsOnly([]), 50);

        self::assertSame([], $page['entries']);
        self::assertNull($page['nextCursor']);
        self::assertSame([], $page['matchedWords']);
    }

    public function testTheMatchedWordsReachThePage(): void
    {
        $result = new EntrySearchResultModel([$this->row(7)], ['Angular', 'signals']);

        $page = JsonMappers::searchPage()->from($result, 50);

        self::assertSame(['Angular', 'signals'], $page['matchedWords']);
        self::assertCount(1, $page['entries']);
    }

    /**
     * An engine-less implementation reports no matched words, and the client
     * falls back to marking the literal terms it already holds. The key is
     * present either way so one client path reads it.
     */
    public function testAResultWithoutMatchedWordsStillCarriesTheKey(): void
    {
        $page = JsonMappers::searchPage()->from(EntrySearchResultModel::rowsOnly([$this->row(7)]), 50);

        self::assertArrayHasKey('matchedWords', $page);
        self::assertSame([], $page['matchedWords']);
    }

    /**
     * Indexed search can match more ids than hydrate (a ghost left by a failed async index delete); SearchPage must
     * still offer a cursor then, or the client thinks the results ended.
     */
    public function testAFullEngineMatchStillOffersACursorWhenARowWasDropped(): void
    {
        $result = new EntrySearchResultModel([$this->row(7)], ['angular'], matchCount: 2);

        $page = JsonMappers::searchPage()->from($result, 2);

        self::assertNotNull(
            $page['nextCursor'],
            'A row the caller cannot see must not truncate a full page of engine matches.',
        );
    }

    /** A genuinely final page, where the engine matched fewer ids than the limit, still ends pagination. */
    public function testAShortEngineMatchOffersNoNextCursor(): void
    {
        $result = new EntrySearchResultModel([$this->row(7)], ['angular'], matchCount: 1);

        $page = JsonMappers::searchPage()->from($result, 2);

        self::assertNull($page['nextCursor']);
    }

    /**
     * LikeEntrySearch's row count is its match count, so rowsOnly() defaults matchCount to count($rows) and a full
     * page keeps its cursor.
     */
    public function testTheDatabasePathOffersACursorFromRowCountAlone(): void
    {
        $result = EntrySearchResultModel::rowsOnly([$this->row(7)]);

        $page = JsonMappers::searchPage()->from($result, 1);

        self::assertNotNull($page['nextCursor']);
    }

    /**
     * SearchPage forwards where the search says to resume, so a page whose tail was read does not re-read it, and an
     * empty one does not stop.
     */
    public function testTheResumePointDecidesTheCursor(): void
    {
        $resumeAfter = new EntryCursor(new \DateTimeImmutable('2026-07-10T00:00:00Z'), 4);
        $result = new EntrySearchResultModel([], ['angular'], matchCount: 1, resumeAfter: $resumeAfter);

        $page = JsonMappers::searchPage()->from($result, 1);

        self::assertSame([], $page['entries']);
        self::assertNotNull($page['nextCursor'], 'A fully-read page must still advance the cursor.');
        $cursor = EntryCursor::decode($page['nextCursor']);
        self::assertSame(4, $cursor->id);
    }

    private function row(int $id): EntryListRow
    {
        $entry = new Entry(
            new Feed('https://example.com/feed.xml'),
            'guid',
            'https://example.com/entry',
            'Angular ships',
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable('2026-07-10T00:00:00Z'),
        );
        self::assignId($entry, $id);

        return new EntryListRow(
            entry: $entry,
            subscription: new EntryListRowSubscription(1, 'Example'),
            marks: new EntryListRowMarks(
                isHidden: false,
                favoritedAt: null,
                keptAt: null,
                isLiked: false,
                viewedAt: null,
                sharedAt: null,
                computedSortInstant: null,
            ),
            markedReadUntil: null,
        );
    }
}
