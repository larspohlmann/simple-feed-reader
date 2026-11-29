<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\MutedEntry;
use App\Entity\Subscription;
use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Model\MutedEntryRowModel;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MutedEntry>
 */
final class MutedEntryRepository extends ServiceEntityRepository
{
    private const int INSERT_CHUNK_SIZE = 500;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MutedEntry::class);
    }

    /**
     * Stores each (user, entry) pair once: a pair already stored keeps its first term.
     *
     * @param list<MutedEntryRowModel> $rows
     *
     * @return int the rows written
     */
    public function insertMissing(array $rows, \DateTimeImmutable $mutedAt): int
    {
        $connection = $this->getEntityManager()->getConnection();
        $insertIgnore = DatabasePlatform::insertIgnoreClause($connection);
        $stamp = $mutedAt->format('Y-m-d H:i:s');
        $written = 0;
        foreach (array_chunk($rows, self::INSERT_CHUNK_SIZE) as $chunk) {
            $parameters = [];
            foreach ($chunk as $row) {
                array_push($parameters, $row->userId, $row->entryId, $row->mutedTermId, $stamp);
            }
            $written += (int) $connection->executeStatement(
                sprintf(
                    'INSERT %s INTO muted_entry (user_id, entry_id, muted_term_id, muted_at) VALUES %s',
                    $insertIgnore,
                    implode(', ', array_fill(0, \count($chunk), '(?, ?, ?, ?)')),
                ),
                $parameters,
            );
        }

        return $written;
    }

    /** @param list<int> $entryIds */
    public function deleteForEntries(array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }

        $this->getEntityManager()->createQuery(
            sprintf('DELETE FROM %s mutedEntry WHERE IDENTITY(mutedEntry.entry) IN (:entryIds)', MutedEntry::class),
        )
            ->setParameter('entryIds', $entryIds)
            ->execute();
    }

    /** @return list<int> */
    public function findEntryIdsForTerm(int $termId): array
    {
        /** @var list<array{entryId: int|string}> $rows */
        $rows = $this->createQueryBuilder('mutedEntry')
            ->select('IDENTITY(mutedEntry.entry) AS entryId')
            ->where('IDENTITY(mutedEntry.mutedTerm) = :term')
            ->setParameter('term', $termId)
            ->orderBy('entryId')
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $row): int => (int) $row['entryId'], $rows);
    }

    /**
     * @param list<int> $entryIds
     *
     * @return array<int, MutedTermDefinitionModel> keyed by entry id
     */
    public function findReasonsForUser(int $userId, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        /** @var list<array{entryId: int|string, kind: MutedTermKind, reasonTerm: string}> $rows */
        $rows = $this->createQueryBuilder('mutedEntry')
            ->select('IDENTITY(mutedEntry.entry) AS entryId', 'mutedTerm.kind AS kind', 'mutedTerm.term AS reasonTerm')
            ->join('mutedEntry.mutedTerm', 'mutedTerm')
            ->where('IDENTITY(mutedEntry.user) = :user')
            ->andWhere('IDENTITY(mutedEntry.entry) IN (:entryIds)')
            ->setParameter('user', $userId)
            ->setParameter('entryIds', $entryIds)
            ->getQuery()
            ->getResult();

        $reasons = [];
        foreach ($rows as $row) {
            $reasons[(int) $row['entryId']] = new MutedTermDefinitionModel($row['kind'], $row['reasonTerm']);
        }

        return $reasons;
    }

    /** @return array<int, int> term id => the entries it hides in feeds the user follows, exempt ones left out */
    public function countHiddenByTermForUser(int $userId): array
    {
        /** @var list<array{termId: int|string, hiddenCount: int|string}> $rows */
        $rows = $this->createQueryBuilder('mutedEntry')
            ->select('IDENTITY(mutedEntry.mutedTerm) AS termId', 'COUNT(DISTINCT e.id) AS hiddenCount')
            ->join('mutedEntry.entry', 'e')
            ->join(Subscription::class, 's', 'WITH', 's.feed = e.feed AND s.user = mutedEntry.user')
            ->where('IDENTITY(mutedEntry.user) = :user')
            ->andWhere(MutedEntryDql::buildMutedOnly('e'))
            ->groupBy('mutedEntry.mutedTerm')
            ->setParameter('user', $userId)
            ->getQuery()
            ->getScalarResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['termId']] = (int) $row['hiddenCount'];
        }

        return $counts;
    }

    public function hasAnyForUser(int $userId): bool
    {
        return [] !== $this->createQueryBuilder('mutedEntry')
            ->select('1')
            ->where('IDENTITY(mutedEntry.user) = :user')
            ->setParameter('user', $userId)
            ->setMaxResults(1)
            ->getQuery()
            ->getScalarResult();
    }
}
