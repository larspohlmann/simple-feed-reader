<?php

declare(strict_types=1);

namespace App\Repository;

use App\Enum\ListOrder;
use App\Pagination\EntryCursor;
use App\Service\Library\Search\Model\SearchTermsModel;

/**
 * The parameter object for a search read. Sits beside EntryQuery because it is
 * the same kind of thing: everything one repository read needs, in one value.
 */
final readonly class EntrySearchQuery
{
    /** The effective page size — already clamped, never the raw request value. */
    public int $limit;

    public function __construct(
        public int $userId,
        public SearchTermsModel $terms,
        public ?EntryCursor $cursor = null,
        int $limit = EntryQuery::DEFAULT_LIMIT,
        public bool $unread = false,
        public ListOrder $order = ListOrder::NewestFirst,
        public bool $onlySavedSearchFeeds = false,
    ) {
        $this->limit = EntryQuery::clampLimit($limit);
    }

    /** The newest matches a saved search with these terms would show: read ones too, switched-off feeds left out. */
    public static function forSavedSearch(int $userId, SearchTermsModel $terms): self
    {
        return new self($userId, $terms, limit: EntryQuery::MAX_LIMIT, onlySavedSearchFeeds: true);
    }

    #[\NoDiscard]
    public function withoutReadFilter(): self
    {
        return new self(
            $this->userId,
            $this->terms,
            $this->cursor,
            $this->limit,
            false,
            $this->order,
            $this->onlySavedSearchFeeds,
        );
    }

    public function ordering(): EntryListOrdering
    {
        return EntryListOrdering::byPublishedDate($this->order);
    }
}
