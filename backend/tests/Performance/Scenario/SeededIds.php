<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use Doctrine\DBAL\Connection;

/** Finds the rows a scenario aims at in the seeded dataset, so no scenario hard-codes an id. */
final readonly class SeededIds
{
    public function __construct(private Connection $connection)
    {
    }

    public function findBusiestSubscriptionId(int $userId): int
    {
        return $this->requireId(
            'SELECT subscription.id FROM subscription'
            . ' JOIN entry ON entry.feed_id = subscription.feed_id'
            . ' WHERE subscription.user_id = :userId'
            . ' GROUP BY subscription.id ORDER BY COUNT(entry.id) DESC, subscription.id LIMIT 1',
            ['userId' => $userId],
            'a busiest subscription',
        );
    }

    public function findParentTagId(int $userId): int
    {
        return $this->requireId(
            'SELECT parent.id FROM tag AS parent'
            . ' JOIN tag AS child ON child.parent_id = parent.id'
            . ' WHERE parent.user_id = :userId AND parent.parent_id IS NULL'
            . ' GROUP BY parent.id ORDER BY parent.id LIMIT 1',
            ['userId' => $userId],
            'a top-level tag with children',
        );
    }

    /** @return list<int> */
    public function findSavedSearchIds(int $userId): array
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM saved_search WHERE user_id = :userId ORDER BY id',
            ['userId' => $userId],
        );
        if ($ids === []) {
            throw new \LogicException('The dataset holds no saved search for user ' . $userId . '.');
        }

        return array_map(self::toId(...), $ids);
    }

    public function findFirstTrendingStoryId(int $userId): int
    {
        return $this->requireId(
            'SELECT id FROM trending_story WHERE user_id = :userId ORDER BY id LIMIT 1',
            ['userId' => $userId],
            'a trending story',
        );
    }

    /** @param array<string, int> $parameters */
    private function requireId(string $sql, array $parameters, string $description): int
    {
        $id = $this->connection->fetchOne($sql, $parameters);
        if ($id === false) {
            throw new \LogicException('The dataset holds no ' . $description . '.');
        }

        return self::toId($id);
    }

    private static function toId(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : throw new \LogicException('A seeded id is not numeric.');
    }
}
