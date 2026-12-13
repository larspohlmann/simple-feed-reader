<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending;

use App\Enum\TrendingWindow;
use App\Repository\TrendingSnapshotRepository;
use App\Repository\TrendingStoryHistoryRepository;
use App\Repository\TrendingStoryPlacementRepository;
use App\Service\Curation\Trending\Exception\TrendingBuildBusyException;
use App\Service\Curation\Trending\Model\StoredStoryModel;
use App\Service\Curation\Trending\Model\StoryAssignmentModel;
use App\Service\Curation\Trending\Model\StoryBuildModel;
use App\Service\Curation\Trending\Model\StoryMatchModel;
use App\Service\Curation\Trending\Model\TrendingTickReportModel;
use App\Service\Curation\Trending\Pass\BuildStopwatch;
use App\Service\Foundation\Clock\NaiveUtcClock;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Adds the entries that arrived since the day window's last update to its stored stories, between full builds, under
 * the build lock and in one transaction (#2906). The full build stays the window's correction.
 */
final readonly class TrendingDayTick
{
    public function __construct(
        private TrendingGrouping $grouping,
        private StoryTickGrouping $tickGrouping,
        private FallbackTitles $fallbackTitles,
        private TrendingStoryHistoryRepository $history,
        private TrendingStoryPlacementRepository $placements,
        private TrendingSnapshotRepository $snapshots,
        private EntityManagerInterface $entityManager,
        private NaiveUtcClock $clock,
        private TrendingBuildLock $buildLock,
    ) {
    }

    /** @throws TrendingBuildBusyException while a build or another tick of the user holds the lock */
    public function tick(int $userId): TrendingTickReportModel
    {
        return $this->buildLock->run(
            $userId,
            fn (\Closure $refreshLock): TrendingTickReportModel => $this->tickLocked($userId, $refreshLock),
        );
    }

    /** @param \Closure(): void $refreshLock */
    private function tickLocked(int $userId, \Closure $refreshLock): TrendingTickReportModel
    {
        $stopwatch = BuildStopwatch::start();
        $tickedAt = $this->clock->now();
        $lastUpdate = $this->snapshots->lastBuilds($userId)->findUpdatedAt(TrendingWindow::Day);
        if ($lastUpdate === null) {
            return TrendingTickReportModel::nothingArrived($userId, $tickedAt);
        }
        $build = StoryBuildModel::fromBuiltAt($userId, TrendingWindow::Day, $tickedAt);
        $run = $this->grouping->collect($build);
        $placed = $this->placements->findPlacedStories($build);
        $arrived = array_values(array_filter(
            $run->timeline->collectArrivedAfter($lastUpdate),
            static fn (int $entryId): bool => !isset($placed[$entryId]),
        ));
        $match = new StoryMatchModel([], [], 0);
        if ($arrived !== []) {
            $stored = $this->history->storedInWindow($userId, $build->since);
            $match = $this->fallbackTitles->titled(
                $run,
                $this->tickGrouping->group($run, $arrived, $placed, $stored),
                $stored,
                static fn (StoryAssignmentModel $assignment, StoredStoryModel $story): bool => $story->titled,
            );
        }
        unset($run);

        $refreshLock();

        return $this->entityManager->wrapInTransaction(function () use ($build, $match, $placed, $arrived, $stopwatch) {
            $this->write($build, $match, $placed);
            $report = new TrendingTickReportModel(
                $build->userId,
                $build->builtAt,
                \count($arrived),
                $match,
                $stopwatch->elapsedMilliseconds(),
                $stopwatch->peakMemoryBytes(),
            );
            $this->snapshots->recordTick($report);

            return $report;
        });
    }

    /** @param array<int, int> $placed the day window's placements read before grouping, under the same lock */
    private function write(StoryBuildModel $build, StoryMatchModel $match, array $placed): void
    {
        foreach ($match->merges as $merge) {
            $this->history->merge($merge);
        }
        if ($match->assignments !== []) {
            $this->placements->placeUnplaced($build, $this->history->saveAll($build, $match->assignments), $placed);
        }
        $this->placements->unplaceOutside($build);
    }
}
