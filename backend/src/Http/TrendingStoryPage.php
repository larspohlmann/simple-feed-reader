<?php

declare(strict_types=1);

namespace App\Http;

use App\Repository\EntryListRow;
use App\Repository\EntryListSort;
use App\Service\Curation\Trending\Model\TrendingStoryEntriesModel;

/** A story's page of entries, its counts, its unread members and its sources and shares; `lastOpenedAt` is null for a story the reader does not follow. */
final readonly class TrendingStoryPage
{
    public function __construct(
        private EntryPage $entryPage,
        private StoryCardJson $storyCardJson,
    ) {
    }

    /**
     * @return array{
     *   entries: list<array<string, mixed>>,
     *   nextCursor: string|null,
     *   story: array{
     *     id: int,
     *     title: string,
     *     synopsis: string|null,
     *     outletCount: int,
     *     shareCount: int,
     *     rising: bool,
     *     newSourceCount: int,
     *     newSourcesSince: string,
     *     memberCount: int,
     *     followed: bool,
     *     createdAt: string,
     *     lastAddedAt: string,
     *   }|null,
     *   title: string|null,
     *   synopsis: string|null,
     *   memberCount: int,
     *   unreadCount: int,
     *   unreadEntryIds: list<int>,
     *   outletCount: int,
     *   shareCount: int,
     *   lastOpenedAt: string|null,
     *   newEntryIds: list<int>,
     * }
     */
    public function from(TrendingStoryEntriesModel $result, int $limit): array
    {
        $page = $this->entryPage->from($result->rows, $limit, EntryListSort::PublishedDate);
        $page['entries'] = array_map(
            static fn (array $entry, EntryListRow $row): array => $entry + [
                'joinedAt' => $result->joinedAtByEntry[$row->entry->requireId()]->format(\DateTimeInterface::ATOM),
                'effectiveAt' => $row->entry->getEffectiveDate()->format(\DateTimeInterface::ATOM),
            ],
            $page['entries'],
            $result->rows,
        );

        $face = $result->face();

        return $page + [
            'story' => $face === null ? null : $this->storyCardJson->from($face),
            'title' => $result->heading?->title,
            'synopsis' => $result->heading?->synopsis,
            'memberCount' => $result->memberCount,
            'unreadCount' => \count($result->unreadEntryIds),
            'unreadEntryIds' => $result->unreadEntryIds,
            'outletCount' => $result->sources->outletCount,
            'shareCount' => $result->sources->shareCount,
            'lastOpenedAt' => $result->lastOpenedAt?->format(\DateTimeInterface::ATOM),
            'newEntryIds' => $result->newEntryIds(),
        ];
    }
}
