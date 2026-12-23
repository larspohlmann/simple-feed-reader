<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Enum\MutedTermKind;
use App\Repository\Exception\RecordNotFoundException;
use App\Service\Library\Mute\Model\MutedTermModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MutedTerm>
 */
final class MutedTermRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MutedTerm::class);
    }

    /** @return list<MutedTerm> lowest id first */
    public function findForUser(int $userId): array
    {
        /** @var list<MutedTerm> $terms */
        $terms = $this->createQueryBuilder('term')
            ->addSelect('subscription')
            ->leftJoin('term.subscriptions', 'subscription')
            ->where('IDENTITY(term.user) = :user')
            ->setParameter('user', $userId)
            ->orderBy('term.id')
            ->getQuery()
            ->getResult();

        return $terms;
    }

    /** @return list<MutedTerm> the terms that chose it, lowest id first */
    public function findAllForSubscription(Subscription $subscription): array
    {
        /** @var list<MutedTerm> $terms */
        $terms = $this->createQueryBuilder('term')
            ->where(':subscription MEMBER OF term.subscriptions')
            ->setParameter('subscription', $subscription)
            ->orderBy('term.id')
            ->getQuery()
            ->getResult();

        return $terms;
    }

    /**
     * @param list<int> $userIds
     *
     * @return list<MutedTermModel> lowest id first
     */
    public function findModelsForUsers(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        /**
         * @var list<array{
         *     id: int|string, userId: int|string, kind: MutedTermKind, needle: string, allFeeds: bool,
         * }> $rows
         */
        $rows = $this->createQueryBuilder('term')
            ->select(
                'term.id AS id',
                'IDENTITY(term.user) AS userId',
                'term.kind AS kind',
                'term.normalizedTerm AS needle',
                'term.allFeeds AS allFeeds',
            )
            ->where('IDENTITY(term.user) IN (:userIds)')
            ->setParameter('userIds', $userIds)
            ->orderBy('term.id')
            ->getQuery()
            ->getArrayResult();

        $restricted = array_filter($rows, static fn (array $row): bool => !$row['allFeeds']);
        $feedIds = $this->findChosenFeedIds(
            array_values(array_map(static fn (array $row): int => (int) $row['id'], $restricted)),
        );

        return array_map(
            static fn (array $row): MutedTermModel => new MutedTermModel(
                (int) $row['id'],
                (int) $row['userId'],
                $row['kind'],
                $row['needle'],
                $row['allFeeds'] ? null : $feedIds[(int) $row['id']],
            ),
            $rows,
        );
    }

    /**
     * @param list<int> $termIds
     *
     * @return array<int, list<int>> keyed by term id, every one asked for; empty when its feeds are all gone
     */
    public function findChosenFeedIds(array $termIds): array
    {
        if ($termIds === []) {
            return [];
        }

        /** @var list<array{termId: int|string, feedId: int|string}> $rows */
        $rows = $this->createQueryBuilder('term')
            ->select('term.id AS termId', 'IDENTITY(subscription.feed) AS feedId')
            ->innerJoin('term.subscriptions', 'subscription')
            ->where('term.id IN (:termIds)')
            ->setParameter('termIds', $termIds)
            ->orderBy('term.id')
            ->addOrderBy('subscription.id')
            ->getQuery()
            ->getScalarResult();

        $feedIds = array_fill_keys($termIds, []);
        foreach ($rows as $row) {
            $feedIds[(int) $row['termId']][] = (int) $row['feedId'];
        }

        return $feedIds;
    }

    public function countForUser(int $userId): int
    {
        return (int) $this->createQueryBuilder('term')
            ->select('COUNT(term.id)')
            ->where('IDENTITY(term.user) = :user')
            ->setParameter('user', $userId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function existsForUser(int $userId, MutedTermKind $kind, string $normalizedTerm): bool
    {
        return null !== $this->createQueryBuilder('term')
            ->select('term.id')
            ->where('IDENTITY(term.user) = :user')
            ->andWhere('term.kind = :kind')
            ->andWhere('term.normalizedTerm = :normalizedTerm')
            ->setParameter('user', $userId)
            ->setParameter('kind', $kind)
            ->setParameter('normalizedTerm', $normalizedTerm)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function requireOneForUser(int $userId, int $termId): MutedTerm
    {
        $term = $this->createQueryBuilder('term')
            ->where('term.id = :id')
            ->andWhere('IDENTITY(term.user) = :user')
            ->setParameter('id', $termId)
            ->setParameter('user', $userId)
            ->getQuery()
            ->getOneOrNullResult();

        return $term instanceof MutedTerm ? $term : throw new RecordNotFoundException('No such muted term.');
    }

    /** Unlike find(), a managed term takes the stored values and a deleted one gives null. */
    public function findStored(int $termId): ?MutedTerm
    {
        $term = $this->createQueryBuilder('term')
            ->where('term.id = :id')
            ->setParameter('id', $termId)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $term instanceof MutedTerm ? $term : null;
    }

    /** @return list<int> lowest first */
    public function findBackfillingTermIds(): array
    {
        /** @var list<int|string> $termIds */
        $termIds = $this->createQueryBuilder('term')
            ->select('term.id')
            ->where('term.matchedUpToEntryId < term.backfillCeilingEntryId')
            ->orderBy('term.id')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $termIds);
    }

    public function hasBackfilling(): bool
    {
        return [] !== $this->createQueryBuilder('term')
            ->select('1')
            ->where('term.matchedUpToEntryId < term.backfillCeilingEntryId')
            ->setMaxResults(1)
            ->getQuery()
            ->getScalarResult();
    }

    public function hasMutedTerm(): bool
    {
        return ExistenceQuery::hasAnyRow($this->createQueryBuilder('term')->select('term.id'));
    }
}
