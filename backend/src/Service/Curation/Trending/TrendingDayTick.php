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
use App\Service\Curation\Trending\SnapshotBuilder\TrendingSnapshotBuilder;
use App\Service\Foundation\Clock\NaiveUtcClock;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * Adds the entries that arrived since the day window's last update to its stored stories, between full builds, under
 * the builder's lock and in one transaction (#2906). The full build stays the window's correction.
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
        private LockFactory $lockFactory,
    ) {
    }

    /** @throws TrendingBuildBusyException while a build or another tick of the user holds the lock */
    public function tick(int $userId): TrendingTickReportModel
    {
        $lock = $this->lockFactory->createLock(
            TrendingSnapshotBuilder::LOCK_NAME . '-' . $userId,
            TrendingSnapshotBuilder::LOCK_TTL_SECONDS,
        );
        if (!$lock->acquire()) {
            throw new TrendingBuildBusyException();
        }

        try {
            return $this->tickLocked($userId, $lock);
        } finally {
            $lock->release();
        }
    }

    private function tickLocked(int $userId, LockInterface $lock): TrendingTickReportModel
    {
        $stopwatch = BuildStopwatch::start();
        $tickedAt = $this->clock->now();
        $lastUpdate = $this->snapshots->lastBuilds($userId)->findUpdatedAt(TrendingWindow::Day);
        if ($lastUpdate === null) {
            return TrendingTickReportModel::nothingArrived($userId, $tickedAt);
        }
        $build = StoryBuildModel::fromBuiltAt($userId, TrendingWindow::Day, $tickedAt);
        $run = $this->grouping->collect($build);
        $arrived = $run->timeline->collectArrivedAfter($lastUpdate);
        $stored = $this->history->storedInWindow($userId, $build->since);
        $match = $this->fallbackTitles->titled(
            $run,
            $this->tickGrouping->group($run, $arrived, $this->placements->findPlacedStories($build), $stored),
            $stored,
            static fn (StoryAssignmentModel $assignment, StoredStoryModel $story): bool => $story->titled,
        );
        unset($run);

        $this->refreshLock($lock);

        return $this->entityManager->wrapInTransaction(function () use ($build, $match, $arrived, $stopwatch) {
            $this->write($build, $match);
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

    private function refreshLock(LockInterface $lock): void
    {
        try {
            $lock->refresh();
        } catch (LockExceptionInterface $exception) {
            throw new TrendingBuildBusyException(previous: $exception);
        }
    }

    private function write(StoryBuildModel $build, StoryMatchModel $match): void
    {
        foreach ($match->merges as $merge) {
            $this->history->merge($merge);
        }
        $this->placements->placeUnplaced($build, $this->history->saveAll($build, $match->assignments));
        $this->placements->unplaceOutside($build);
    }
}
