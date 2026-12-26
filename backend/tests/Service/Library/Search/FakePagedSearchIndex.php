<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Search;

use App\Enum\ListOrder;
use App\Pagination\EntryCursor;
use App\Service\Library\Search\Index\Model\IndexMatchesModel;
use App\Service\Library\Search\Index\Model\IndexSearchModel;
use App\Service\Library\Search\Index\SearchIndexReader\SearchIndexReaderInterface;

/** Pages over its hits by order, cursor and limit as the engine does, and records each search. */
final class FakePagedSearchIndex implements SearchIndexReaderInterface
{
    /** @var list<IndexSearchModel> */
    public array $searches = [];

    /** @param list<EntryCursor> $hits newest first */
    public function __construct(private readonly array $hits)
    {
    }

    public function find(IndexSearchModel $search): IndexMatchesModel
    {
        $this->searches[] = $search;
        $page = \array_slice($this->findHitsAfter($search->cursor, $search->order), 0, $search->limit);

        return new IndexMatchesModel(
            array_map(static fn (EntryCursor $hit): int => $hit->id, $page),
            ['page ' . \count($this->searches)],
            array_last($page),
        );
    }

    public function findMany(array $searches): array
    {
        return array_map($this->find(...), $searches);
    }

    /** @return list<EntryCursor> */
    private function findHitsAfter(?EntryCursor $cursor, ListOrder $order): array
    {
        $hits = $order->arrange($this->hits);
        if ($cursor === null) {
            return $hits;
        }
        $later = $order === ListOrder::NewestFirst ? -1 : 1;

        return array_values(array_filter(
            $hits,
            static fn (EntryCursor $hit): bool
                => ([$hit->sortInstant, $hit->id] <=> [$cursor->sortInstant, $cursor->id]) === $later,
        ));
    }
}
