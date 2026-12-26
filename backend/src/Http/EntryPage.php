<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\Rule;
use App\Pagination\EntryCursor;
use App\Repository\EntryListRow;
use App\Repository\EntryListSort;
use App\Repository\EntryQuery;
use App\Service\Library\Rule\Model\RuleConditionModel;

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
     * As from(), each entry naming the rule that hides it; null when its mute went between the two reads.
     *
     * @param list<EntryListRow>             $rows
     * @param array<int, RuleConditionModel> $reasons keyed by entry id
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
     * A muted page narrowed to one rule names it at the top, so a client heads the page before any row arrives
     * and when none does.
     *
     * @param array{entries: list<array<string, mixed>>, nextCursor: string|null} $page
     *
     * @return array{
     *     entries: list<array<string, mixed>>,
     *     nextCursor: string|null,
     *     rule?: array{kind: string, term: string},
     * }
     */
    public function withMutedRule(array $page, ?Rule $rule): array
    {
        if ($rule === null) {
            return $page;
        }

        return $page + ['rule' => ['kind' => $rule->getKind()->value, 'term' => $rule->getTerm()]];
    }

    /**
     * As from(), for a read that can return fewer rows than it matched (search drops ghost ids, hidden entries and, in
     * an unread search, read ones): $matchCount decides whether a next page exists, and it starts after $resumeAfter,
     * else after the last row, so a page whose rows were all dropped still advances.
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
        ?EntryCursor $resumeAfter = null,
    ): array {
        $nextStart = $matchCount >= $limit ? $resumeAfter ?? self::buildPosition(array_last($rows), $sort) : null;

        return [
            'entries' => array_map(fn ($row) => $this->entryJson->listRow($row), $rows),
            'nextCursor' => $nextStart === null ? null : EntryCursor::encode($nextStart->sortInstant, $nextStart->id),
        ];
    }

    /** @return array{kind: string, term: string}|null */
    private static function toMutedBy(?RuleConditionModel $reason): ?array
    {
        if ($reason === null) {
            return null;
        }

        return ['kind' => $reason->kind->value, 'term' => $reason->term];
    }

    private static function buildPosition(?EntryListRow $row, EntryListSort $sort): ?EntryCursor
    {
        return $row === null ? null : new EntryCursor($sort->requireInstant($row), $row->entry->requireId());
    }
}
