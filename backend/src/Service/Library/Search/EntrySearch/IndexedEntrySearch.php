<?php

declare(strict_types=1);

namespace App\Service\Library\Search\EntrySearch;

use App\Pagination\EntryCursor;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\EntrySearchQuery;
use App\Repository\FeedRepository;
use App\Service\Library\Search\Index\Model\IndexSearchModel;
use App\Service\Library\Search\Index\SearchIndexReader\SearchIndexReaderInterface;
use App\Service\Library\Search\Model\EntrySearchResultModel;

/**
 * Asks the engine for ids within the caller's subscribed feeds, then hydrates them through
 * EntryListRepository::rowsByIdsForUser, the access check that has the last word. A page can lose all its rows there
 * (ghost ids, entries the reader's lists hide, read ones in an unread search), and the search goes on past it.
 */
final readonly class IndexedEntrySearch implements EntrySearchInterface
{
    /** An unread search over a well-read archive could otherwise walk thousands of hits in one request. */
    private const int MAX_ENGINE_PAGES = 10;

    public function __construct(
        private SearchIndexReaderInterface $index,
        private FeedRepository $feeds,
        private EntryListRepository $entries,
    ) {
    }

    public function search(EntrySearchQuery $query): EntrySearchResultModel
    {
        $feedIds = $query->feedIds ?? $this->feeds->idsSubscribedByUser($query->userId);
        if ($feedIds === []) {
            return EntrySearchResultModel::rowsOnly([]);
        }

        $search = new IndexSearchModel(
            terms: $query->terms,
            feedIds: $feedIds,
            cursor: $query->cursor,
            limit: $query->limit,
            order: $query->order,
        );
        $result = $this->fetchPage($query, $search);
        for ($pages = 1; $pages < self::MAX_ENGINE_PAGES; $pages++) {
            $nextStart = self::findStartPastEmptyPage($result, $query->limit);
            if ($nextStart === null) {
                break;
            }
            $result = $this->fetchPage($query, $search->withCursor($nextStart));
        }

        return $result;
    }

    private function fetchPage(EntrySearchQuery $query, IndexSearchModel $search): EntrySearchResultModel
    {
        $matches = $this->index->find($search);
        $candidates = $query->order->arrange(
            $this->entries->rowsByIdsForUser($query->userId, $matches->entryIds),
        );
        $rows = $query->unread ? $this->unreadOnly($candidates) : $candidates;

        return new EntrySearchResultModel(
            rows: $rows,
            matchedWords: $matches->matchedWords,
            // The engine's count, not count($rows): it may hold matches beyond a page that lost some of its rows.
            matchCount: \count($matches->entryIds),
            resumeAfter: $rows === [] ? $matches->lastHit : self::findLastPosition($candidates),
        );
    }

    /** Null when the page has rows to show, or is the engine's last. */
    private static function findStartPastEmptyPage(EntrySearchResultModel $result, int $limit): ?EntryCursor
    {
        return $result->rows === [] && $result->matchCount >= $limit ? $result->resumeAfter : null;
    }

    /** @param list<EntryListRow> $rows */
    private static function findLastPosition(array $rows): ?EntryCursor
    {
        $last = array_last($rows);

        return $last === null ? null : new EntryCursor($last->entry->getEffectiveDate(), $last->entry->requireId());
    }

    /**
     * The unread rows of a hydrated page — read state is already folded into
     * EntryListRowMarks::$isHidden by the projection. The read rows still counted
     * toward the engine's page, so the caller resumes past them (resumeAfter).
     *
     * @param list<EntryListRow> $candidates
     *
     * @return list<EntryListRow>
     */
    private function unreadOnly(array $candidates): array
    {
        return array_values(array_filter(
            $candidates,
            static fn (EntryListRow $row): bool => !$row->marks->isHidden,
        ));
    }
}
