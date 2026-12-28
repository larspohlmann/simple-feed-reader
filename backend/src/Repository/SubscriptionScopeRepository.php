<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Subscription;
use App\Enum\FeedGroup;
use App\Enum\InclusionSurface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Subscription>
 */
final class SubscriptionScopeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Subscription::class);
    }

    /** @return list<Subscription> */
    public function findForUserByTagId(int $userId, int $tagId): array
    {
        /** @var list<Subscription> $rows */
        $rows = $this->createQueryBuilder('s')
            ->leftJoin('s.feed', 'f')->addSelect('f')
            ->innerJoin('s.subscriptionTags', 'st')->innerJoin('st.tag', 't')
            ->andWhere('s.user = :user')->setParameter('user', $userId)
            ->andWhere('t.id = :tagId')->setParameter('tagId', $tagId)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /** @return list<Subscription> the tag's carriers and its children's, each once */
    public function findForUserInTagScope(int $userId, int $tagId): array
    {
        $qb = $this->createQueryBuilder('s')
            ->leftJoin('s.feed', 'f')->addSelect('f')
            ->andWhere('s.user = :user')->setParameter('user', $userId)
            ->orderBy('s.id', 'ASC');
        TagScopeDql::restrict($qb, 's', $tagId);

        /** @var list<Subscription> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    /** @return list<Subscription> */
    public function findForUserInFeedGroup(int $userId, FeedGroup $group): array
    {
        /** @var list<Subscription> $rows */
        $rows = $this->inFeedGroupQueryBuilder($userId, $group)
            ->addSelect('f')
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /** @return list<int> */
    public function idsForUserInFeedGroup(int $userId, FeedGroup $group): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->inFeedGroupQueryBuilder($userId, $group)
            ->select('s.id')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /** @return list<Subscription> */
    public function findIncludedInAllItemsForUser(int $userId): array
    {
        $qb = $this->createQueryBuilder('s')
            ->andWhere('s.user = :user')->setParameter('user', $userId)
            ->orderBy('s.id', 'ASC');
        InclusionScopeDql::restrict($qb, 's', InclusionSurface::AllItems);
        /** @var list<Subscription> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    /** @return list<Subscription> */
    public function findForUserOnNetwork(int $userId, NetworkScope $networkScope): array
    {
        $qb = $this->createQueryBuilder('s')
            ->join('s.feed', 'f')->addSelect('f')
            ->andWhere('s.user = :userId')->setParameter('userId', $userId)
            ->orderBy('s.id', 'ASC');
        NetworkScopeDql::restrict($qb, 'f', $networkScope);

        /** @var list<Subscription> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    public function isOnNetwork(int $userId, int $subscriptionId): bool
    {
        $networked = $this->createQueryBuilder('s')
            ->select('s.id')
            ->join('s.feed', 'f')
            ->andWhere('s.id = :subscriptionId')->setParameter('subscriptionId', $subscriptionId)
            ->andWhere('s.user = :userId')->setParameter('userId', $userId)
            ->andWhere('f.network IS NOT NULL')
            ->getQuery()
            ->getOneOrNullResult();

        return $networked !== null;
    }

    private function inFeedGroupQueryBuilder(int $userId, FeedGroup $group): QueryBuilder
    {
        $qb = $this->createQueryBuilder('s')
            ->join('s.feed', 'f')
            ->andWhere('s.user = :userId')->setParameter('userId', $userId)
            ->orderBy('s.id', 'ASC');
        FeedGroupDql::restrict($qb, 's', 'f', $group);

        return $qb;
    }
}
