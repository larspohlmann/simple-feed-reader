<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending;

use App\Enum\TrendingWindow;
use App\Repository\EntryListRow;
use App\Repository\TrendingStoryEntryListRepository;
use App\Repository\TrendingStoryFollowRepository;
use App\Repository\TrendingStoryListQuery;
use App\Service\Curation\Trending\Exception\TrendingStoryNotFoundException;
use App\Service\Curation\Trending\Model\TrendingStoryEntriesModel;
use App\Service\Curation\Trending\Model\UnreadMemberModel;
use App\Service\Foundation\Clock\NaiveUtcClock;

/** Lists the entries of a story the reader owns, followed or not. */
final readonly class TrendingStoryEntries
{
    public function __construct(
        private TrendingStoryFollowRepository $follows,
        private TrendingStoryEntryListRepository $entries,
        private NaiveUtcClock $clock,
    ) {
    }

    /** @throws TrendingStoryNotFoundException */
    public function list(TrendingStoryListQuery $query): TrendingStoryEntriesModel
    {
        $lifespan = $this->entries->requireLifespan($query);
        $heading = $this->entries->findHeading($query);
        $lastOpenedAt = $this->follows->lastOpenedAtIfFollowed($query->userId, $query->storyId);
        $rows = $this->entries->listMembers($query);
        $rowIds = array_map(static fn (EntryListRow $row): int => $row->entry->requireId(), $rows);

        return new TrendingStoryEntriesModel(
            $query->storyId,
            $rows,
            $heading,
            $this->entries->countMembersByStory($query->userId, [$query->storyId])[$query->storyId] ?? 0,
            UnreadMemberModel::collectEntryIds(
                $this->entries->findUnreadMembersByStory($query->userId, [$query->storyId])[$query->storyId] ?? [],
            ),
            $this->entries->countSourcesAndShares($query, TrendingWindow::risingSince($this->clock->now())),
            $lastOpenedAt,
            $this->entries->joinedAtByEntry($query, $rowIds),
            $lifespan,
        );
    }
}
