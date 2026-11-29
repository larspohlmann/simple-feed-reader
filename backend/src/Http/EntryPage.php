<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\MutedTerm;
use App\Pagination\EntryCursor;
use App\Repository\EntryListRow;
use App\Repository\EntryListSort;
use App\Repository\EntryQuery;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;

/** The `{entries, nextCursor}` shape of every keyset-paginated entry list; the one place the cursor is decided. */
final readonly class EntryPage
{
    public function __construct(
        private EntryJson $entryJson,
    ) {
    }

    /**
     * @param list<EntryListRow> $rows
     * @param int                $limit the clamped `EntryQuery::$limit`, never the raw `?limit=`: against a raw 500,
     *                                  a full page of MAX_LIMIT rows would look short and end the list
     *
     * @return array{entries: list<array<string, mixed>>, nextCursor: string|null}
     */
    public function from(array $rows, int $limit, EntryListSort $sort): array
    {
        return $this->withMatchCount($rows, $limit, \count($rows), $sort);
    }

    /**
     * As from(), each entry naming the term that hides it; null when its mute went between the two reads.
     *
     * @param list<EntryListRow>             $rows
     * @param array<int, MutedTermDefinitionModel>   $reasons keyed by entry id
     *
     * @return array{entries: list<array<string, mixed>>, nextCursor: string|null}
     */
    public function fromMuted(array $rows, array $reasons, int $limit, EntryListSort $sort): array
    {
        $page = $this->from($rows, $limit, $sort);
        $page['entries'] = array_map(
            static fn (array $entry, EntryListRow $row): array => $entry + [
                'mutedBy' => self::toMutedBy($reasons[$row->entry->requireId()] ?? null),
            ],
            $page['entries'],
            $rows,
        );

        return $page;
    }

    /**
     * A muted page narrowed to one term names it at the top, so a client heads the page before any row arrives
     * and when none does.
     *
     * @param array{entries: list<array<string, mixed>>, nextCursor: string|null} $page
     *
     * @return array{
     *     entries: list<array<string, mixed>>,
     *     nextCursor: string|null,
     *     mutedTerm?: array{kind: string, term: string},
     * }
     */
    public function withMutedTerm(array $page, ?MutedTerm $term): array
    {
        if ($term === null) {
            return $page;
        }

        return $page + ['mutedTerm' => ['kind' => $term->getKind()->value, 'term' => $term->getTerm()]];
    }

    /**
     * As from(), for a read that can return fewer rows than it matched (search hydration drops ids the caller may not
     * see): $matchCount decides whether a next page exists, and a post-filtered read resumes past $continuationRow,
     * its last candidate, so a page whose rows were all filtered out still advances.
     *
     * @param list<EntryListRow> $rows
     *
     * @return array{entries: list<array<string, mixed>>, nextCursor: string|null}
     */
    public function withMatchCount(
        array $rows,
        int $limit,
        int $matchCount,
        EntryListSort $sort,
        ?EntryListRow $continuationRow = null,
    ): array {
        $resumeAfter = $continuationRow ?? array_last($rows);
        $nextCursor = $matchCount >= $limit ? self::cursorFromRow($resumeAfter, $sort) : null;

        return [
            'entries' => array_map(fn ($row) => $this->entryJson->listRow($row), $rows),
            'nextCursor' => $nextCursor,
        ];
    }

    /** @return array{kind: string, term: string}|null */
    private static function toMutedBy(?MutedTermDefinitionModel $reason): ?array
    {
        if ($reason === null) {
            return null;
        }

        return ['kind' => $reason->kind->value, 'term' => $reason->term];
    }

    private static function cursorFromRow(?EntryListRow $row, EntryListSort $sort): ?string
    {
        // Every candidate was dropped by hydration: no row to resume past, so the list ends. The next
        // app:search:reindex clears the ghost ids.
        if ($row === null) {
            return null;
        }

        return EntryCursor::encode($sort->requireInstant($row), $row->entry->requireId());
    }
}
