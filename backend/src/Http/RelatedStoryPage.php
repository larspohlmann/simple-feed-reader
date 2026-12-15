<?php

declare(strict_types=1);

namespace App\Http;

use App\Repository\EntryListSort;
use App\Service\Curation\Trending\Model\RelatedStoryEntriesModel;

/** A page of the articles related through a story, with their total. */
final readonly class RelatedStoryPage
{
    public function __construct(private EntryPage $entryPage)
    {
    }

    /**
     * @return array{
     *     entries: list<array<string, mixed>>,
     *     nextCursor: string|null,
     *     memberCount: int,
     *     story: array{id: int, followed: bool}|null,
     * }
     */
    public function from(RelatedStoryEntriesModel $result, int $limit): array
    {
        return $this->entryPage->from($result->rows, $limit, EntryListSort::PublishedDate)
            + [
                'memberCount' => $result->memberCount,
                'story' => $result->story === null
                    ? null
                    : ['id' => $result->story->storyId, 'followed' => $result->story->followed],
            ];
    }
}
