<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\BulkInsert;
use App\Entity\TrendingStoryPlacement;
use App\Service\Curation\Trending\Model\StoryBuildModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Where each window places a reader's entries (#2272), apart from the re-pointing a story merge does.
 *
 * @extends ServiceEntityRepository<TrendingStoryPlacement>
 */
final class TrendingStoryPlacementRepository extends ServiceEntityRepository
{
    /** Rows per statement: 4 placeholders a row, kept under SQLite's historical 999. */
    private const int INSERT_ROWS = 120;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TrendingStoryPlacement::class);
    }

    /**
     * Writes only the difference to what the window placed before.
     *
     * @param array<int, int> $storyIdByEntry
     *
     * @return int the entries whose placement changed
     */
    public function place(StoryBuildModel $build, array $storyIdByEntry): int
    {
        $placed = $this->findPlacedStories($build);
        $leaving = array_diff_assoc($placed, $storyIdByEntry);
        $arriving = array_diff_assoc($storyIdByEntry, $placed);
        foreach (array_chunk(array_keys($leaving), self::INSERT_ROWS) as $chunk) {
            $this->getEntityManager()->getConnection()->executeStatement(
                'DELETE FROM trending_story_placement WHERE user_id = ? AND time_window = ? AND entry_id IN (?)',
                [$build->userId, $build->window->value, $chunk],
                [ParameterType::INTEGER, ParameterType::STRING, ArrayParameterType::INTEGER],
            );
        }
        $this->insertPlacements($build, $arriving);

        return \count($leaving + $arriving);
    }

    /** @return array<int, int> the story of each entry the reader's window places, by entry id */
    public function findPlacedStories(StoryBuildModel $build): array
    {
        /** @var array<int, int|string> $placed */
        $placed = $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            'SELECT entry_id, story_id FROM trending_story_placement WHERE user_id = ? AND time_window = ?',
            [$build->userId, $build->window->value],
        );

        return array_map(intval(...), $placed);
    }

    /**
     * Adds the placements the window lacks and never moves or deletes one.
     *
     * @param array<int, int> $storyIdByEntry
     *
     * @return int the placements inserted
     */
    public function placeUnplaced(StoryBuildModel $build, array $storyIdByEntry): int
    {
        $arriving = array_diff_key($storyIdByEntry, $this->findPlacedStories($build));
        $this->insertPlacements($build, $arriving);

        return \count($arriving);
    }

    /** @return int the window's placements of entries older than its start, deleted */
    public function unplaceOutside(StoryBuildModel $build): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM trending_story_placement WHERE user_id = ? AND time_window = ? AND EXISTS ('
            . 'SELECT 1 FROM entry WHERE entry.id = trending_story_placement.entry_id AND entry.effective_date < ?)',
            [$build->userId, $build->window->value, self::stored($build->since)],
        );
    }

    /** @param array<int, int> $storyIdByEntry */
    private function insertPlacements(StoryBuildModel $build, array $storyIdByEntry): void
    {
        BulkInsert::into(
            'INSERT INTO trending_story_placement (user_id, time_window, entry_id, story_id)',
            self::INSERT_ROWS,
        )->rows(
            $this->getEntityManager()->getConnection(),
            array_map(
                static fn (int $entryId, int $storyId): array => [
                    $build->userId,
                    $build->window->value,
                    $entryId,
                    $storyId,
                ],
                array_keys($storyIdByEntry),
                $storyIdByEntry,
            ),
        );
    }

    private static function stored(\DateTimeImmutable $moment): string
    {
        return $moment->format('Y-m-d H:i:s');
    }
}
