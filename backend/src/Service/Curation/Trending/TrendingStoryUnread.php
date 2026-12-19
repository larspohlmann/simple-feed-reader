<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending;

use App\Enum\TrendingWindow;
use App\Repository\TrendingStoryEntryListRepository;
use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\UnreadMemberModel;

/** The unread members of each story a reader's Trending window shows, as the story's own page counts them (#3104). */
final readonly class TrendingStoryUnread
{
    public function __construct(
        private ReaderWindows $readerWindows,
        private TrendingStoryEntryListRepository $storyEntries,
    ) {
    }

    /** @return array<int, list<int>> each shown story's unread entry ids by ascending id, by story id */
    public function forReader(int $userId, TrendingWindow $window): array
    {
        $storyIds = RankedStoryModel::collectStoryIds($this->readerWindows->shownStories($userId, $window));
        $unreadMembers = $this->storyEntries->findUnreadMembersByStory($userId, $storyIds);
        $unreadByStory = [];
        foreach ($storyIds as $storyId) {
            $unreadByStory[$storyId] = UnreadMemberModel::collectEntryIds($unreadMembers[$storyId] ?? []);
        }

        return $unreadByStory;
    }
}
