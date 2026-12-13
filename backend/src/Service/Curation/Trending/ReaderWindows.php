<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending;

use App\Enum\TrendingWindow;
use App\Repository\TrendingSnapshotRepository;
use App\Repository\TrendingStoryRepository;
use App\Service\Curation\Trending\Model\RankedStoryModel;
use App\Service\Curation\Trending\Model\ReaderWindowModel;
use App\Service\Curation\Trending\Model\ShorterWindowStoriesModel;
use App\Service\Foundation\Clock\NaiveUtcClock;

/**
 * Cuts a window to one reader: the threshold from how many of their feeds were active at its last build, relaxed
 * until five stories show (D38), and the stories they are shown in a shorter window, which this one leaves out unless
 * it would show members older than that window (D41).
 */
final readonly class ReaderWindows
{
    public function __construct(
        private TrendingSnapshotRepository $snapshots,
        private TrendingStoryRepository $stories,
        private NaiveUtcClock $clock,
    ) {
    }

    public function loadWindow(int $userId, TrendingWindow $window): ReaderWindowModel
    {
        [$reader] = $this->cut($userId, $window);

        return $reader;
    }

    /**
     * The stories the reader is shown: those ranked at MULTIPLE_SOURCES that reach the relaxed minimum, a prefix of
     * that ranking since it runs widest first.
     *
     * @return list<RankedStoryModel>
     */
    public function shownStories(int $userId, TrendingWindow $window): array
    {
        [$reader, $widest] = $this->cut($userId, $window);

        return array_values(array_filter(
            $widest,
            static fn (RankedStoryModel $story): bool => $story->outletCount >= $reader->minimumOutlets,
        ));
    }

    /** @return array{ReaderWindowModel, list<RankedStoryModel>} */
    private function cut(int $userId, TrendingWindow $window): array
    {
        $leftOut = $this->findShorterWindowStories($userId, $window);
        $atMultipleSources = new ReaderWindowModel($userId, $window, TrendingWindow::MULTIPLE_SOURCES, $leftOut);
        $widest = $this->stories->rankedForUser($atMultipleSources, TrendingStories::MAX_STORIES);
        $minimum = $this->relaxedMinimum($atMultipleSources, $widest);

        return [new ReaderWindowModel($userId, $window, $minimum, $leftOut), $widest];
    }

    /**
     * The preferred minimum, lowered to the outlets of the last of the widest stories worth showing when fewer would
     * show at it, or to MULTIPLE_SOURCES when not even that many show at all.
     *
     * @param list<RankedStoryModel> $widest
     */
    private function relaxedMinimum(ReaderWindowModel $atMultipleSources, array $widest): int
    {
        $lastWorthShowing = $widest[TrendingWindow::STORIES_WORTH_SHOWING - 1] ?? null;
        if ($lastWorthShowing === null) {
            return TrendingWindow::MULTIPLE_SOURCES;
        }
        $window = $atMultipleSources->window;
        $activeFeeds = $this->snapshots->lastBuilds($atMultipleSources->userId)->activeFeedCount($window);

        return min($window->computeMinimumOutlets($activeFeeds), $lastWorthShowing->outletCount);
    }

    private function findShorterWindowStories(int $userId, TrendingWindow $window): ?ShorterWindowStoriesModel
    {
        $shorter = $window->shorterWindow();
        if ($shorter === null) {
            return null;
        }
        $storyIds = RankedStoryModel::collectStoryIds($this->shownStories($userId, $shorter));
        if ($storyIds === []) {
            return null;
        }

        return new ShorterWindowStoriesModel($storyIds, $shorter->startBefore($this->clock->now()));
    }
}
