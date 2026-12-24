<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\BulkInsert;
use App\Entity\EntryLabelRemoval;
use App\Entity\Label;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EntryLabelRemoval>
 */
final class EntryLabelRemovalRepository extends ServiceEntityRepository
{
    private const int INSERT_CHUNK_SIZE = 500;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EntryLabelRemoval::class);
    }

    /** @param list<int> $entryIds */
    public function addMissing(int $labelId, array $entryIds): void
    {
        $connection = $this->getEntityManager()->getConnection();
        BulkInsert::into(
            \sprintf(
                'INSERT %s INTO entry_label_removal (label_id, entry_id)',
                DatabasePlatform::insertIgnoreClause($connection),
            ),
            self::INSERT_CHUNK_SIZE,
        )->rows($connection, array_map(static fn (int $entryId): array => [$labelId, $entryId], $entryIds));
    }

    /** @param list<int> $entryIds */
    public function forget(int $labelId, array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }

        $this->getEntityManager()->createQuery(\sprintf(
            'DELETE FROM %s removal WHERE removal.label = :label AND removal.entry IN (:entryIds)',
            EntryLabelRemoval::class,
        ))
            ->setParameter('label', $labelId)
            ->setParameter('entryIds', $entryIds)
            ->execute();
    }

    public function deleteForUser(int $userId): void
    {
        $this->getEntityManager()->createQuery(\sprintf(
            'DELETE FROM %s removal WHERE removal.label IN (SELECT label.id FROM %s label WHERE label.user = :user)',
            EntryLabelRemoval::class,
            Label::class,
        ))
            ->setParameter('user', $userId)
            ->execute();
    }
}
