<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TrendingSnapshot;
use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\TrendingBuildReportModel;
use App\Service\Curation\Trending\Model\TrendingLastBuildsModel;
use App\Service\Curation\Trending\Model\TrendingTickReportModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The one writer of Trending's snapshot rows: each build replaces its user's window.
 *
 * @extends ServiceEntityRepository<TrendingSnapshot>
 */
final class TrendingSnapshotRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TrendingSnapshot::class);
    }

    public function lastBuilds(int $userId): TrendingLastBuildsModel
    {
        /**
         * @var list<array{
         *     time_window: string, built_at: string, duration_ms: int|string, active_feed_count: int|string,
         *     ticked_at: string|null, tick_duration_ms: int|string|null,
         * }> $rows
         */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT time_window, built_at, duration_ms, active_feed_count, ticked_at, tick_duration_ms'
            . ' FROM trending_snapshot WHERE user_id = ?',
            [$userId],
        );

        $builtAt = [];
        $durations = [];
        $activeFeedCounts = [];
        $tickedAt = [];
        $tickDurations = [];
        foreach ($rows as $row) {
            $window = $row['time_window'];
            $builtAt[$window] = NaiveUtc::parse($row['built_at']);
            $durations[$window] = (int) $row['duration_ms'];
            $activeFeedCounts[$window] = (int) $row['active_feed_count'];
            if ($row['ticked_at'] !== null) {
                $tickedAt[$window] = NaiveUtc::parse($row['ticked_at']);
                $tickDurations[$window] = (int) $row['tick_duration_ms'];
            }
        }

        return new TrendingLastBuildsModel($builtAt, $durations, $activeFeedCounts, $tickedAt, $tickDurations);
    }

    /** Only the day ticks; a reader whose day was never built has no row, so nothing changes. */
    public function recordTick(TrendingTickReportModel $report): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE trending_snapshot SET ticked_at = ?, tick_duration_ms = ? WHERE user_id = ? AND time_window = ?',
            [
                $report->tickedAt->format('Y-m-d H:i:s'),
                $report->durationMilliseconds,
                $report->userId,
                TrendingWindow::Day->value,
            ],
        );
    }

    /**
     * The caller writes the stories and this row in one transaction, so the reader keeps the old ones until the commit.
     * The fresh row has no tick: the build is the window's latest update again.
     */
    public function recordSnapshot(TrendingBuildReportModel $report): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            'DELETE FROM trending_snapshot WHERE user_id = ? AND time_window = ?',
            [$report->userId, $report->window->value],
        );
        $connection->insert('trending_snapshot', [
            'user_id' => $report->userId,
            'time_window' => $report->window->value,
            'built_at' => $report->builtAt->format('Y-m-d H:i:s'),
            'entry_count' => $report->entryCount,
            'active_feed_count' => $report->activeFeedCount,
            'story_count' => $report->storyCount,
            'duration_ms' => $report->durationMilliseconds,
            'peak_memory_bytes' => $report->peakMemoryBytes,
        ]);
    }
}
