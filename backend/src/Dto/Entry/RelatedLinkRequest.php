<?php

declare(strict_types=1);

namespace App\Dto\Entry;

use App\Pagination\EntryCursor;
use App\Repository\EntryListPage;
use App\Repository\EntryQuery;
use Symfony\Component\Validator\Constraints as Assert;

/** The link whose stories a related-articles list reads, and the page of it. */
final readonly class RelatedLinkRequest
{
    public function __construct(
        #[Assert\NotBlank]
        public string $url = '',
        public ?string $cursor = null,
        public int $limit = EntryQuery::DEFAULT_LIMIT,
    ) {
    }

    public function toListPage(): EntryListPage
    {
        return new EntryListPage(EntryCursor::fromRequestValue($this->cursor), $this->limit);
    }
}
