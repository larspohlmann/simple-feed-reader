<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\MutedTerm;
use App\Enum\MutedTermKind;
use App\Repository\Exception\RecordNotFoundException;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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

    /** @return list<MutedTerm> */
    public function findForUser(int $userId): array
    {
        return $this->findForUsers([$userId]);
    }

    /**
     * @param list<int> $userIds
     *
     * @return list<MutedTerm>
     */
    public function findForUsers(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        /** @var list<MutedTerm> $terms */
        $terms = $this->createQueryBuilder('term')
            ->where('IDENTITY(term.user) IN (:userIds)')
            ->setParameter('userIds', $userIds)
            ->orderBy('term.id')
            ->getQuery()
            ->getResult();

        return $terms;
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

    /** @return list<MutedTerm> */
    public function findBackfilling(): array
    {
        /** @var list<MutedTerm> $terms */
        $terms = $this->createQueryBuilder('term')
            ->where('term.matchedUpToEntryId < term.backfillCeilingEntryId')
            ->orderBy('term.id')
            ->getQuery()
            ->getResult();

        return $terms;
    }
}
