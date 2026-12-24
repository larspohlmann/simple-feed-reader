<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\BulkInsert;
use App\Entity\Entry;
use App\Entity\LemmyPost;
use App\Entity\PostCommunity;
use App\Entity\Subscription;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<LemmyPost> */
final class LemmyPostRepository extends ServiceEntityRepository
{
    private const int ROWS_PER_STATEMENT = 100;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LemmyPost::class);
    }

    /**
     * @param list<int> $canonicalItemIds
     *
     * @return array<int, LemmyPost> keyed by canonical item id
     */
    public function findByCanonicalItemIds(array $canonicalItemIds): array
    {
        if ($canonicalItemIds === []) {
            return [];
        }

        /** @var list<LemmyPost> $rows */
        $rows = $this->createQueryBuilder('post')
            ->where('IDENTITY(post.canonicalItem) IN (:canonicalItemIds)')
            ->setParameter('canonicalItemIds', $canonicalItemIds)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        $byItemId = [];
        foreach ($rows as $row) {
            $byItemId[$row->getCanonicalItem()->requireId()] = $row;
        }

        return $byItemId;
    }

    /** @return list<string> the community addresses of the Lemmy posts in the feeds this user subscribes to */
    public function findCommunityUrlsForUser(int $userId): array
    {
        /** @var list<array{url: string}> $rows */
        $rows = $this->createQueryBuilder('post')
            ->select('DISTINCT post.communityUrl AS url')
            ->join(Entry::class, 'entry', 'ON', 'entry.canonicalItem = post.canonicalItem')
            ->join(
                Subscription::class,
                'subscription',
                'ON',
                'subscription.feed = entry.feed AND subscription.user = :userId',
            )
            ->andWhere('post.communityUrl IS NOT NULL')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'url');
    }

    /**
     * Upserts, because two copies of one new post can be stored at once; the later community wins.
     *
     * @param array<int, PostCommunity> $communitiesByItemId
     */
    public function storeCommunities(array $communitiesByItemId): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $onConflict = DatabasePlatform::buildUpsertClause(
            $connection,
            ['canonical_item_id'],
            ['community_identity', 'community_url'],
        );

        BulkInsert::into(
            'INSERT INTO lemmy_post (canonical_item_id, community_identity, community_url)',
            self::ROWS_PER_STATEMENT,
            $onConflict,
        )->rows($connection, array_map(
            static fn (int $itemId, PostCommunity $community): array
                => [$itemId, $community->identity, $community->url],
            array_keys($communitiesByItemId),
            $communitiesByItemId,
        ));
    }
}
