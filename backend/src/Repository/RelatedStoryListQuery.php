<?php

declare(strict_types=1);

namespace App\Repository;

/** One read of the members of several of a reader's stories, less the article or link they are related to. */
final readonly class RelatedStoryListQuery
{
    public function __construct(
        public int $userId,
        /** @var non-empty-list<int> */
        public array $storyIds,
        public RelatedStoryExclusion $exclusion,
        public EntryListPage $page = new EntryListPage(),
    ) {
    }
}
