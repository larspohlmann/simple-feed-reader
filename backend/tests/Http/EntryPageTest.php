<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Entity\Entry;
use App\Entity\Exception\UnpersistedEntityException;
use App\Entity\Feed;
use App\Entity\Rule;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Http\EntryPage;
use App\Pagination\EntryCursor;
use App\Repository\EntryListRow;
use App\Repository\EntryListRowMarks;
use App\Repository\EntryListRowSubscription;
use App\Repository\EntryListSort;
use App\Repository\EntryQuery;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Tests\Support\AssignsEntityIds;
use App\Tests\Support\JsonMappers;
use PHPUnit\Framework\TestCase;

final class EntryPageTest extends TestCase
{
    use AssignsEntityIds;

    public function testAShortPageOffersNoNextCursor(): void
    {
        $page = JsonMappers::entryPage()->from([], 50, EntryListSort::PublishedDate);

        self::assertSame([], $page['entries']);
        self::assertNull($page['nextCursor']);
    }

    public function testAFullPageOffersACursorFromTheLastRow(): void
    {
        $newerDate = new \DateTimeImmutable('2026-07-12T00:00:00Z');
        $olderDate = new \DateTimeImmutable('2026-07-10T00:00:00Z');
        // Rows arrive newest-first, the order EntryListRepository::listForUser
        // returns them in; the cursor must key off the OLDEST (last) row so a
        // client asking for "what comes after this page" gets older entries.
        $newer = $this->rowForEntry(3, $newerDate);
        $older = $this->rowForEntry(1, $olderDate);

        $page = JsonMappers::entryPage()->from([$newer, $older], 2, EntryListSort::PublishedDate);

        self::assertNotNull($page['nextCursor']);
        $cursor = EntryCursor::decode($page['nextCursor']);
        $expectedSortInstant = $olderDate->format(\DateTimeInterface::ATOM);
        self::assertSame($expectedSortInstant, $cursor->sortInstant->format(\DateTimeInterface::ATOM));
        self::assertSame(1, $cursor->id);
        // Pins the cursor to the LAST row specifically: a regression that swaps
        // array_key_last() for array_key_first() in EntryPage would produce the
        // newer row's id (3) here instead, and this assertion names that failure.
        self::assertNotSame($newer->entry->getId(), $cursor->id);
    }

    public function testASingleRowAtLimitOneOffersACursor(): void
    {
        // A $limit of 1 must still require at least 1 row before offering a
        // cursor. A regression that raised the floor to 2 would make this one
        // row look like a short page and drop the cursor.
        $row = $this->rowForEntry(9, new \DateTimeImmutable('2026-07-12T00:00:00Z'));

        $page = JsonMappers::entryPage()->from([$row], 1, EntryListSort::PublishedDate);

        self::assertNotNull($page['nextCursor']);
        $cursor = EntryCursor::decode($page['nextCursor']);
        self::assertSame(9, $cursor->id);
    }

    /**
     * The page size must be the query's clamped limit: passing the raw request value would read a full page of
     * MAX_LIMIT rows as short and end the list.
     */
    public function testAFullPageFromARequestAboveTheCeilingStillOffersACursor(): void
    {
        $query = new EntryQuery(userId: 1, limit: EntryQuery::MAX_LIMIT + 50);
        $rows = [];
        for ($id = 1; $id <= EntryQuery::MAX_LIMIT; $id++) {
            $rows[] = $this->rowForEntry($id, new \DateTimeImmutable('2026-07-12T00:00:00Z'));
        }

        $page = JsonMappers::entryPage()->from($rows, $query->limit, EntryListSort::PublishedDate);

        self::assertNotNull(
            $page['nextCursor'],
            'A page filled to MAX_LIMIT is full; passing the unclamped 150 here would read it as short.',
        );
    }

    public function testANarrowedMutedPageNamesItsRule(): void
    {
        $created = new \DateTimeImmutable('2026-11-29');
        $user = new User('page-term@example.com', $created);
        $handle = 'alice@example.social';
        $rule = new Rule($user, RuleAction::Mute, RuleConditionKind::Account, $handle, $handle, $created);
        $page = JsonMappers::entryPage()->fromMuted([], [], 1, EntryListSort::PublishedDate);

        self::assertSame(
            ['kind' => 'account', 'term' => 'alice@example.social'],
            JsonMappers::entryPage()->withMutedRule($page, $rule)['mutedTerm'] ?? null,
        );
        self::assertSame($page, JsonMappers::entryPage()->withMutedRule($page, null));
    }

    public function testAMutedPageNamesEachEntrysReason(): void
    {
        $muted = $this->rowForEntry(9, new \DateTimeImmutable('2026-07-12T00:00:00Z'));
        $unexplained = $this->rowForEntry(4, new \DateTimeImmutable('2026-07-10T00:00:00Z'));
        $reasons = [9 => new RuleConditionModel(RuleConditionKind::Words, '(g+)')];

        $page = JsonMappers::entryPage()->fromMuted([$muted, $unexplained], $reasons, 2, EntryListSort::PublishedDate);

        self::assertSame(['kind' => 'words', 'term' => '(g+)'], $page['entries'][0]['mutedBy']);
        self::assertNull($page['entries'][1]['mutedBy']);
        self::assertNotNull($page['nextCursor']);
    }

    public function testAnEntryWithNoIdRaisesALogicException(): void
    {
        // requireId() is the only guard between a not-yet-persisted entry
        // and a cursor built from a null id. rowForEntryWithoutId leaves the
        // id unset, exactly as a freshly constructed, unflushed Entry would.
        $row = $this->rowForEntryWithoutId(new \DateTimeImmutable('2026-07-12T00:00:00Z'));

        $this->expectException(UnpersistedEntityException::class);
        $this->expectExceptionMessage(Entry::class);

        JsonMappers::entryPage()->from([$row], 1, EntryListSort::PublishedDate);
    }

    /**
     * Hydration can drop an id the caller's subscription join rejects, so withMatchCount() must decide on the engine's
     * count: a full page of matches with one dropped id must not look short.
     */
    public function testAFullMatchCountStillOffersACursorWhenARowWasDropped(): void
    {
        $row = $this->rowForEntry(9, new \DateTimeImmutable('2026-07-12T00:00:00Z'));

        // The engine matched 2 ids (matchCount: 2) but only 1 hydrated.
        $page = JsonMappers::entryPage()->withMatchCount([$row], 2, 2, EntryListSort::PublishedDate);

        self::assertNotNull(
            $page['nextCursor'],
            'A row dropped after a full engine match must not end pagination.',
        );
        $cursor = EntryCursor::decode($page['nextCursor']);
        self::assertSame(9, $cursor->id);
    }

    /** A genuinely final page, where the engine matched fewer ids than the limit, still ends the list. */
    public function testAShortMatchCountOffersNoNextCursorEvenWithRows(): void
    {
        $row = $this->rowForEntry(9, new \DateTimeImmutable('2026-07-12T00:00:00Z'));

        $page = JsonMappers::entryPage()->withMatchCount([$row], 2, 1, EntryListSort::PublishedDate);

        self::assertNull($page['nextCursor']);
    }

    /**
     * A full page of matches whose every id was dropped has no row to build a cursor from: the list ends instead of
     * failing or inventing one.
     */
    public function testAFullMatchCountWithNoSurvivingRowsOffersNoNextCursor(): void
    {
        $page = JsonMappers::entryPage()->withMatchCount([], 2, 2, EntryListSort::PublishedDate);

        self::assertSame([], $page['entries']);
        self::assertNull($page['nextCursor']);
    }

    /**
     * withMatchCount() is what from() delegates to; passing count($rows) as the
     * match count must reproduce from()'s own behaviour exactly, so the two
     * never drift apart for the plain entry list.
     */
    public function testWithMatchCountEqualToRowCountMatchesOf(): void
    {
        $row = $this->rowForEntry(9, new \DateTimeImmutable('2026-07-12T00:00:00Z'));

        self::assertSame(
            JsonMappers::entryPage()->from([$row], 1, EntryListSort::PublishedDate),
            JsonMappers::entryPage()->withMatchCount([$row], 1, 1, EntryListSort::PublishedDate),
        );
    }

    /**
     * A post-filtered read resumes past the last candidate it saw, not the last row it shows, so a page whose tail
     * was filtered away still advances.
     */
    public function testAContinuationRowDecidesTheCursorOverTheLastReturnedRow(): void
    {
        $shown = $this->rowForEntry(9, new \DateTimeImmutable('2026-07-12T00:00:00Z'));
        $resumeAfter = $this->rowForEntry(4, new \DateTimeImmutable('2026-07-10T00:00:00Z'));

        $page = JsonMappers::entryPage()->withMatchCount([$shown], 2, 2, EntryListSort::PublishedDate, $resumeAfter);

        self::assertNotNull($page['nextCursor']);
        $cursor = EntryCursor::decode($page['nextCursor']);
        self::assertSame(4, $cursor->id, 'The cursor must resume past the continuation row, not the shown row.');
    }

    /**
     * The fully-filtered page: every row was dropped, but a continuation row
     * still names where to resume, so pagination continues rather than ending.
     */
    public function testAContinuationRowKeepsAnEmptyPageGoing(): void
    {
        $resumeAfter = $this->rowForEntry(4, new \DateTimeImmutable('2026-07-10T00:00:00Z'));

        $page = JsonMappers::entryPage()->withMatchCount([], 1, 1, EntryListSort::PublishedDate, $resumeAfter);

        self::assertSame([], $page['entries']);
        self::assertNotNull($page['nextCursor'], 'A fully-filtered page must still advance the cursor.');
        $cursor = EntryCursor::decode($page['nextCursor']);
        self::assertSame(4, $cursor->id);
    }

    public function testTheViewedSortEncodesTheViewedInstantNotThePublishDate(): void
    {
        // The Recently-read list orders by when the entry was opened, so its
        // cursor must carry viewedAt — not the (older, unrelated) publish date.
        $publishedAt = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $viewedAt = new \DateTimeImmutable('2026-07-20T09:30:00Z');
        $row = $this->rowForEntry(7, $publishedAt, $viewedAt);

        $page = JsonMappers::entryPage()->from([$row], 1, EntryListSort::ViewedAt);

        self::assertNotNull($page['nextCursor']);
        $cursor = EntryCursor::decode($page['nextCursor']);
        self::assertSame(
            $viewedAt->format(\DateTimeInterface::ATOM),
            $cursor->sortInstant->format(\DateTimeInterface::ATOM),
        );
        self::assertSame(7, $cursor->id);
    }

    public function testTheViewedSortRejectsARowWithoutAViewedInstant(): void
    {
        // A row in the viewed list always carries viewedAt; a null here means the
        // projection and the isViewed filter disagree, which must fail loudly.
        $row = $this->rowForEntry(7, new \DateTimeImmutable('2026-07-01T00:00:00Z'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A viewed entry list row must carry a viewedAt instant.');

        JsonMappers::entryPage()->from([$row], 1, EntryListSort::ViewedAt);
    }

    private function rowForEntry(
        int $id,
        \DateTimeImmutable $effectiveDate,
        ?\DateTimeImmutable $viewedAt = null,
    ): EntryListRow {
        $row = $this->rowForEntryWithoutId($effectiveDate, $viewedAt);
        self::assignId($row->entry, $id);

        return $row;
    }

    private function rowForEntryWithoutId(
        \DateTimeImmutable $effectiveDate,
        ?\DateTimeImmutable $viewedAt = null,
    ): EntryListRow {
        $entry = new Entry(
            new Feed('https://example.com/feed.xml'),
            'guid-no-id',
            'https://example.com/entry-no-id',
            'Angular ships',
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            $effectiveDate,
        );

        return new EntryListRow(
            entry: $entry,
            subscription: new EntryListRowSubscription(1, 'Example'),
            marks: new EntryListRowMarks(
                isHidden: false,
                favoritedAt: null,
                keptAt: null,
                isLiked: false,
                viewedAt: $viewedAt,
                sharedAt: null,
                computedSortInstant: null,
            ),
            markedReadUntil: null,
        );
    }
}
