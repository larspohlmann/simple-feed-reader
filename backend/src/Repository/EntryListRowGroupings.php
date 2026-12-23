<?php

declare(strict_types=1);

namespace App\Repository;

final readonly class EntryListRowGroupings
{
    public function __construct(
        /** @var list<array{id: int, slug: string, term: string}> owned saved searches this entry belongs to, sidebar order */
        public array $savedSearches = [],
        /** @var list<array{id: int, name: string, color: ?string, icon: ?string}> the reader's own labels on this entry, in the user's label order */
        public array $labels = [],
        /** the Trending story the entry is part of, null without one of two or more entries */
        public ?EntryListRowStory $story = null,
    ) {
    }
}
