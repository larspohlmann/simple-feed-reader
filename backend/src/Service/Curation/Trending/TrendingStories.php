<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending;

use App\Entity\User;
use App\Enum\TrendingWindow;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\ReadingSettingsRepository;
use App\Repository\TrendingSnapshotRepository;
use App\Repository\TrendingStoryEntryListRepository;
use App\Repository\TrendingStoryFollowRepository;
use App\Repository\TrendingStoryRepository;
use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\ShownEntriesModel;
use App\Service\Curation\Trending\Model\ShownRowModel;
use App\Service\Curation\Trending\Model\StoryReaderStateModel;
use App\Service\Curation\Trending\Model\TrendingPageModel;
use App\Service\Curation\Trending\Pass\StoryCardSource;
use App\Service\Library\EntryList\EntryListRowEnricher;

/** One reader's Trending: their own snapshot cut to their threshold (#2017, #2328). */
final readonly class TrendingStories
{
    public const int MAX_STORIES = 15;

    public function __construct(
        private TrendingStoryRepository $stories,
        private ReaderWindows $readerWindows,
        private TrendingSnapshotRepository $snapshots,
        private EntryListRepository $entryList,
        private EntryListRowEnricher $enricher,
        private ReadingSettingsRepository $readingSettings,
        private TrendingStoryFollowRepository $follows,
        private TrendingStoryEntryListRepository $storyEntries,
    ) {
    }

    public function forReader(int $userId, TrendingWindow $window): TrendingPageModel
    {
        $ranked = $this->ranked($userId, $window);

        return new TrendingPageModel(
            $window,
            $this->snapshots->lastBuilds($userId)->findUpdatedAt($window),
            $this->loadCardSource($userId, $window, $ranked)->buildCards($ranked),
        );
    }

    /** The stories the 24h tab shows the reader, opened or not; runs no query while Trending is off (D39). */
    public function countDayStories(User $user): int
    {
        if (!$this->readingSettings->forUser($user)->isTrendingEnabled()) {
            return 0;
        }

        $userId = $user->requireId();
        $storyIds = RankedStoryModel::collectStoryIds($this->ranked($userId, TrendingWindow::Day));
        $shown = $this->stories->shownEntriesByStory(TrendingWindow::Day, $storyIds);

        return $shown->countStoriesAmong($this->collectVisibleEntryIds($userId, $shown));
    }

    /** @return list<RankedStoryModel> */
    private function ranked(int $userId, TrendingWindow $window): array
    {
        return $this->readerWindows->shownStories($userId, $window);
    }

    /** @param list<RankedStoryModel> $ranked */
    private function loadCardSource(int $userId, TrendingWindow $window, array $ranked): StoryCardSource
    {
        $storyIds = RankedStoryModel::collectStoryIds($ranked);
        $shown = $this->stories->shownEntriesByStory($window, $storyIds);

        return new StoryCardSource(
            $shown->entryIdsByStory(),
            $this->rowsByEntryId($userId, $shown),
            $this->readerStatesByStory($userId, $window, $storyIds),
            $this->stories->findHeadings($storyIds),
        );
    }

    /**
     * @param list<int> $storyIds
     *
     * @return array<int, StoryReaderStateModel>
     */
    private function readerStatesByStory(int $userId, TrendingWindow $window, array $storyIds): array
    {
        $viewed = array_flip($this->stories->viewedStoryIds($userId, $window, $storyIds));
        $followed = array_flip($this->follows->followedStoryIds($userId, $storyIds));
        $unreadMembers = $this->storyEntries->findUnreadMembersByStory($userId, $storyIds);
        $states = [];
        foreach ($storyIds as $storyId) {
            $states[$storyId] = StoryReaderStateModel::fromUnreadMembers(
                isset($viewed[$storyId]),
                isset($followed[$storyId]),
                $unreadMembers[$storyId] ?? [],
            );
        }

        return $states;
    }

    /**
     * Every row is indexed, a copy the list folded into another row's duplicates too, with the article it is about.
     *
     * @return array<int, ShownRowModel>
     */
    private function rowsByEntryId(int $userId, ShownEntriesModel $shownEntries): array
    {
        $rows = $this->entryList->rowsByIdsForUser($userId, $shownEntries->entryIds());
        $rowsByEntryId = [];
        foreach ($this->enricher->enrichContent($rows, $userId) as $row) {
            $rowId = $row->entry->requireId();
            foreach ([$row, ...$row->duplicates] as $shown) {
                $shownId = $shown->entry->requireId();
                $rowsByEntryId[$shownId] = new ShownRowModel(
                    $shown->withDuplicates([]),
                    self::buildArticleKey($shown, $shownEntries->resolveLinkHash($shownId, $rowId)),
                );
            }
        }

        return $rowsByEntryId;
    }

    /** @return list<int> the shown entries the list keeps for the reader, a copy folded under another row included */
    private function collectVisibleEntryIds(int $userId, ShownEntriesModel $shownEntries): array
    {
        $visible = [];
        foreach ($this->entryList->rowsByIdsForUser($userId, $shownEntries->entryIds()) as $row) {
            foreach ([$row, ...$row->duplicates] as $kept) {
                $visible[] = $kept->entry->requireId();
            }
        }

        return $visible;
    }

    /** An outlet's row is about its own article, a post's about the shared link its first card names. */
    private static function buildArticleKey(EntryListRow $row, ?string $linkHash): string
    {
        return $row->keyBy($row->isFromAnOutlet() ? $row->entry->getLocation()->getUrlHash() : $linkHash);
    }
}
