<?php

declare(strict_types=1);

namespace App\Service\Library\EntryList;

use App\Repository\EntryListRowStory;
use App\Repository\RelatedStoryEntryListRepository;
use App\Repository\TrendingStoryEntryListRepository;

/** Names the one Trending story a list row shows: the latest joined of those with another entry to read. */
final readonly class EntryStories
{
    private const int MIN_ENTRY_COUNT = 2;

    public function __construct(
        private RelatedStoryEntryListRepository $relatedStories,
        private TrendingStoryEntryListRepository $storyMembers,
    ) {
    }

    /**
     * @param list<int> $entryIds
     *
     * @return array<int, EntryListRowStory> an entry without a story of two or more entries has no key
     */
    public function findByEntry(int $userId, array $entryIds): array
    {
        $storyIdsByEntry = $this->relatedStories->findStoryIdsByEntry($userId, $entryIds);
        $storyIds = array_values(array_unique(array_merge(...array_values($storyIdsByEntry))));
        $entryCounts = array_filter(
            $this->storyMembers->countMembersByStory($userId, $storyIds),
            static fn (int $entryCount): bool => $entryCount >= self::MIN_ENTRY_COUNT,
        );

        $stories = [];
        foreach ($storyIdsByEntry as $entryId => $newestFirst) {
            $storyId = array_find($newestFirst, static fn (int $storyId): bool => isset($entryCounts[$storyId]));
            if ($storyId !== null) {
                $stories[$entryId] = new EntryListRowStory($storyId, $entryCounts[$storyId]);
            }
        }

        return $stories;
    }
}
