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
        [$reader] = $this->cut($userId, $window, $this->findShorterWindowStories($userId, $window));

        return $reader;
    }

    /**
     * The stories the reader is shown: those ranked at MULTIPLE_SOURCES that are rising or reach the relaxed minimum,
     * in the ranking's order; a story with fewer sources than one below it may show, never the top five hidden.
     *
     * @return list<RankedStoryModel>
     */
    public function shownStories(int $userId, TrendingWindow $window): array
    {
        return $this->addShownUpTo($userId, $window, [])[$window->value];
    }

    /**
     * The stories the reader is shown in every window, each window ranked once.
     *
     * @return array<string, list<RankedStoryModel>> keyed by the window's value
     */
    public function collectShownStoriesByWindow(int $userId): array
    {
        $shown = [];
        foreach (TrendingWindow::cases() as $window) {
            $shown = $this->addShownUpTo($userId, $window, $shown);
        }

        return $shown;
    }

    /**
     * @param array<string, list<RankedStoryModel>> $shown the windows already ranked
     *
     * @return array<string, list<RankedStoryModel>> $shown with this window and every shorter one
     */
    private function addShownUpTo(int $userId, TrendingWindow $window, array $shown): array
    {
        if (isset($shown[$window->value])) {
            return $shown;
        }
        $shorter = $window->shorterWindow();
        $leftOut = null;
        if ($shorter !== null) {
            $shown = $this->addShownUpTo($userId, $shorter, $shown);
            $leftOut = $this->buildShorterWindowStories($shorter, $shown[$shorter->value]);
        }
        [$reader, $widest] = $this->cut($userId, $window, $leftOut);
        $shown[$window->value] = array_values(array_filter(
            $widest,
            static fn (RankedStoryModel $story): bool => $story->isRising()
                || $story->outletCount >= $reader->minimumOutlets,
        ));

        return $shown;
    }

    /** @return array{ReaderWindowModel, list<RankedStoryModel>} */
    private function cut(int $userId, TrendingWindow $window, ?ShorterWindowStoriesModel $leftOut): array
    {
        $atMultipleSources = new ReaderWindowModel(
            $userId,
            $window,
            TrendingWindow::MULTIPLE_SOURCES,
            $leftOut,
            TrendingWindow::risingSince($this->clock->now()),
        );
        $widest = $this->stories->rankedForUser($atMultipleSources, TrendingStories::MAX_STORIES);
        $minimum = $this->relaxedMinimum($atMultipleSources, $widest);

        return [$atMultipleSources->withMinimumOutlets($minimum), $widest];
    }

    /**
     * The preferred minimum, lowered to the fewest sources among the top stories worth showing when fewer would show
     * at it, or to MULTIPLE_SOURCES when not even that many are ranked. Rising stories show regardless and do not
     * count. The ranking is by coverage, so the summed counts of its top stories are not in order.
     *
     * @param list<RankedStoryModel> $widest
     */
    private function relaxedMinimum(ReaderWindowModel $atMultipleSources, array $widest): int
    {
        $established = array_filter(
            $widest,
            static fn (RankedStoryModel $story): bool => !$story->isRising(),
        );
        $worthShowing = \array_slice($established, 0, TrendingWindow::STORIES_WORTH_SHOWING);
        if (\count($worthShowing) < TrendingWindow::STORIES_WORTH_SHOWING) {
            return TrendingWindow::MULTIPLE_SOURCES;
        }
        $window = $atMultipleSources->window;
        $activeFeeds = $this->snapshots->lastBuilds($atMultipleSources->userId)->activeFeedCount($window);

        return min(
            $window->computeMinimumOutlets($activeFeeds),
            min(array_map(static fn (RankedStoryModel $story): int => $story->outletCount, $worthShowing)),
        );
    }

    private function findShorterWindowStories(int $userId, TrendingWindow $window): ?ShorterWindowStoriesModel
    {
        $shorter = $window->shorterWindow();
        if ($shorter === null) {
            return null;
        }

        return $this->buildShorterWindowStories($shorter, $this->shownStories($userId, $shorter));
    }

    /** @param list<RankedStoryModel> $shownInShorter */
    private function buildShorterWindowStories(
        TrendingWindow $shorter,
        array $shownInShorter,
    ): ?ShorterWindowStoriesModel {
        $storyIds = RankedStoryModel::collectStoryIds($shownInShorter);
        if ($storyIds === []) {
            return null;
        }

        return new ShorterWindowStoriesModel($storyIds, $shorter->startBefore($this->clock->now()));
    }
}
