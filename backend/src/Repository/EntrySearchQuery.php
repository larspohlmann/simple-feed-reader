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

    /** @param list<int>|null $feedIds the subscribed feeds to search; null searches them all */
    public function __construct(
        public int $userId,
        public SearchTermsModel $terms,
        public ?EntryCursor $cursor = null,
        int $limit = EntryQuery::DEFAULT_LIMIT,
        public bool $unread = false,
        public ListOrder $order = ListOrder::NewestFirst,
        public ?array $feedIds = null,
    ) {
        $this->limit = EntryQuery::clampLimit($limit);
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
            $this->feedIds,
        );
    }

    public function ordering(): EntryListOrdering
    {
        return EntryListOrdering::byPublishedDate($this->order);
    }
}
