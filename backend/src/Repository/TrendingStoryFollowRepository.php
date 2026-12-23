<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TrendingStoryFollow;
use App\Service\Curation\Trending\Exception\TrendingStoryNotFollowedException;
use App\Service\Curation\Trending\Model\FollowedStoryRowModel;
use App\Service\Outbound\Mail\Digest\DigestFollowedStories\DigestFollowedStoriesInterface;
use App\Service\Outbound\Mail\Digest\Model\DigestStoryModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TrendingStoryFollow>
 */
final class TrendingStoryFollowRepository extends ServiceEntityRepository implements DigestFollowedStoriesInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TrendingStoryFollow::class);
    }

    /** A story followed before keeps its first follow and its last visit. */
    public function follow(int $userId, int $storyId, \DateTimeImmutable $followedAt): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            \sprintf(
                'INSERT %s INTO trending_story_follow (user_id, story_id, followed_at, last_opened_at)'
                . ' VALUES (?, ?, ?, ?)',
                DatabasePlatform::insertIgnoreClause($connection),
            ),
            [$userId, $storyId, $followedAt, $followedAt],
            [Types::INTEGER, Types::INTEGER, Types::DATETIME_IMMUTABLE, Types::DATETIME_IMMUTABLE],
        );
    }

    public function unfollow(int $userId, int $storyId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM trending_story_follow WHERE user_id = ? AND story_id = ?',
            [$userId, $storyId],
        );
    }

    /** @return int the rows changed; MySQL counts none when the visit already had that time */
    public function markOpened(int $userId, int $storyId, \DateTimeImmutable $openedAt): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE trending_story_follow SET last_opened_at = ? WHERE user_id = ? AND story_id = ?',
            [$openedAt, $userId, $storyId],
            [Types::DATETIME_IMMUTABLE, Types::INTEGER, Types::INTEGER],
        );
    }

    /** @return int the rows changed; MySQL counts none when the flag already had that value */
    public function changeDigestInclusion(int $userId, int $storyId, bool $includeInDigest): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE trending_story_follow SET include_in_digest = ? WHERE user_id = ? AND story_id = ?',
            [$includeInDigest, $userId, $storyId],
            [Types::BOOLEAN, Types::INTEGER, Types::INTEGER],
        );
    }

    /** @return \DateTimeImmutable|null null for a story the reader does not follow */
    public function lastOpenedAtIfFollowed(int $userId, int $storyId): ?\DateTimeImmutable
    {
        $lastOpenedAt = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT last_opened_at FROM trending_story_follow WHERE user_id = ? AND story_id = ?',
            [$userId, $storyId],
        );

        return \is_string($lastOpenedAt) ? NaiveUtc::parse($lastOpenedAt) : null;
    }

    /** @throws TrendingStoryNotFollowedException */
    public function requireFollowed(int $userId, int $storyId): void
    {
        if ($this->lastOpenedAtIfFollowed($userId, $storyId) === null) {
            throw new TrendingStoryNotFollowedException(
                \sprintf('User %d does not follow Trending story %d.', $userId, $storyId),
            );
        }
    }

    /**
     * @param list<int> $storyIds
     *
     * @return list<int>
     */
    public function followedStoryIds(int $userId, array $storyIds): array
    {
        if ($storyIds === []) {
            return [];
        }

        /** @var list<int|string> $followed */
        $followed = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT story_id FROM trending_story_follow WHERE user_id = :user AND story_id IN (:storyIds)',
            ['user' => $userId, 'storyIds' => $storyIds],
            ['user' => ParameterType::INTEGER, 'storyIds' => ArrayParameterType::INTEGER],
        );

        return array_map(static fn (int|string $storyId): int => (int) $storyId, $followed);
    }

    /** @return list<FollowedStoryRowModel> newest joined first */
    public function followedBy(int $userId): array
    {
        /**
         * @var list<array{
         *     story_id: int|string, headline: ?string, last_opened_at: string, last_joined_at: string,
         *     include_in_digest: int|string|bool,
         * }> $rows
         */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT follow.story_id, follow.last_opened_at, follow.include_in_digest, story.last_joined_at,'
            . ' ' . TrendingStoryTitleSql::title() . ' AS headline'
            . ' FROM trending_story_follow follow'
            . ' JOIN trending_story story ON story.id = follow.story_id'
            . ' WHERE follow.user_id = ?'
            . ' ORDER BY story.last_joined_at DESC, follow.story_id DESC',
            [$userId],
            [ParameterType::INTEGER],
        );

        return array_map(
            static fn (array $row): FollowedStoryRowModel => new FollowedStoryRowModel(
                (int) $row['story_id'],
                $row['headline'],
                NaiveUtc::parse($row['last_opened_at']),
                NaiveUtc::parse($row['last_joined_at']),
                (bool) $row['include_in_digest'],
            ),
            $rows,
        );
    }

    public function findIncludedInDigestForUser(int $userId): array
    {
        /** @var list<array{story_id: int|string, headline: ?string}> $rows */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT follow.story_id, ' . TrendingStoryTitleSql::title() . ' AS headline'
            . ' FROM trending_story_follow follow'
            . ' JOIN trending_story story ON story.id = follow.story_id'
            . ' LEFT JOIN user_reading_settings settings ON settings.user_id = follow.user_id'
            . ' WHERE follow.user_id = ? AND follow.include_in_digest = ?'
            . ' AND (settings.user_id IS NULL OR settings.trending_enabled = ?)'
            . ' ORDER BY story.last_joined_at DESC, follow.story_id DESC',
            [$userId, true, true],
            [ParameterType::INTEGER, Types::BOOLEAN, Types::BOOLEAN],
        );
        $stories = [];
        foreach ($rows as $row) {
            if ($row['headline'] !== null) {
                $stories[] = new DigestStoryModel((int) $row['story_id'], $row['headline']);
            }
        }

        return $stories;
    }
}
