<?php

declare(strict_types=1);

namespace App\Service\Library\Search\EntrySearch;

use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\EntrySearchQuery;
use App\Repository\FeedRepository;
use App\Service\Library\Search\Index\Model\IndexSearchModel;
use App\Service\Library\Search\Index\SearchIndexReader\SearchIndexReaderInterface;
use App\Service\Library\Search\Model\EntrySearchResultModel;

/**
 * Asks the engine for ids within the caller's subscribed feeds, then hydrates them through
 * EntryListRepository::rowsByIdsForUser, the access check that has the last word. Rows can be missing from the page
 * (ghost ids, entries the reader's lists hide, read ones in an unread search), so it names its own continuationRow.
 */
final readonly class IndexedEntrySearch implements EntrySearchInterface
{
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

        $matches = $this->index->find(new IndexSearchModel(
            terms: $query->terms,
            feedIds: $feedIds,
            cursor: $query->cursor,
            limit: $query->limit,
            order: $query->order,
        ));

        $candidates = $query->order->arrange(
            $this->entries->rowsByIdsForUser($query->userId, $matches->entryIds),
        );

        return new EntrySearchResultModel(
            rows: $query->unread ? $this->unreadOnly($candidates) : $candidates,
            matchedWords: $matches->matchedWords,
            // The engine's count, not count($rows): it may hold matches beyond a page that lost some of its rows.
            matchCount: \count($matches->entryIds),
            continuationRow: array_last($candidates) ?? $this->findLastHit($query, $matches->entryIds),
        );
    }

    /**
     * The last hit in the query's order that the caller's feeds hold, hidden ones included; null when all are ghosts.
     *
     * @param list<int> $entryIds
     */
    private function findLastHit(EntrySearchQuery $query, array $entryIds): ?EntryListRow
    {
        return array_last($query->order->arrange(
            $this->entries->findCompletionRowsForUser($query->userId, $entryIds),
        ));
    }

    /**
     * The unread rows of a hydrated page — read state is already folded into
     * EntryListRowMarks::$isHidden by the projection. The read rows still counted
     * toward the engine's page, so the caller resumes past them (continuationRow).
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
