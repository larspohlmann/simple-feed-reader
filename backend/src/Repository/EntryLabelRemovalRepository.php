<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\BulkInsert;
use App\Entity\EntryLabelRemoval;
use App\Entity\Label;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EntryLabelRemoval>
 */
final class EntryLabelRemovalRepository extends ServiceEntityRepository
{
    private const int INSERT_CHUNK_SIZE = 500;

    private const int ID_CHUNK_SIZE = 500;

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

    /**
     * Moves this user's marks from each source entry onto its target; other users' marks stay put.
     *
     * @param array<int, int> $targetByEntryId
     */
    public function moveToEntries(int $userId, array $targetByEntryId): void
    {
        foreach (array_chunk($targetByEntryId, self::ID_CHUNK_SIZE, true) as $chunk) {
            $this->copyToEntries($userId, $chunk);
            $this->deleteOfUser($userId, array_keys($chunk));
        }
    }

    /**
     * Drops this user's marks where the entry carries the label by hand.
     *
     * @param list<int> $entryIds
     */
    public function forgetWhereLabelledByHand(int $userId, array $entryIds): void
    {
        foreach (array_chunk($entryIds, self::ID_CHUNK_SIZE) as $chunk) {
            $this->getEntityManager()->getConnection()->executeStatement(
                'DELETE FROM entry_label_removal WHERE entry_id IN (:entryIds)'
                . ' AND label_id IN (SELECT id FROM label WHERE user_id = :user)'
                . ' AND EXISTS (SELECT 1 FROM entry_label byHand WHERE byHand.label_id = entry_label_removal.label_id'
                . ' AND byHand.entry_id = entry_label_removal.entry_id AND byHand.rule_id IS NULL)',
                ['entryIds' => $chunk, 'user' => $userId],
                ['entryIds' => ArrayParameterType::INTEGER],
            );
        }
    }

    /** @param non-empty-array<int, int> $targetByEntryId */
    private function copyToEntries(int $userId, array $targetByEntryId): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $target = IdMappingSql::build('source.entry_id', $targetByEntryId);
        $connection->executeStatement(
            \sprintf(
                'INSERT %s INTO entry_label_removal (label_id, entry_id) SELECT source.label_id, %s'
                . ' FROM entry_label_removal source JOIN label ON label.id = source.label_id'
                . ' WHERE source.entry_id IN (:sources) AND label.user_id = :user',
                DatabasePlatform::insertIgnoreClause($connection),
                $target->expression,
            ),
            ['sources' => array_keys($targetByEntryId), 'user' => $userId] + $target->parameters,
            ['sources' => ArrayParameterType::INTEGER] + $target->buildTypes(),
        );
    }

    /** @param list<int> $entryIds */
    private function deleteOfUser(int $userId, array $entryIds): void
    {
        $this->getEntityManager()->createQuery(\sprintf(
            'DELETE FROM %s removal WHERE removal.entry IN (:entryIds)'
            . ' AND removal.label IN (SELECT label.id FROM %s label WHERE label.user = :user)',
            EntryLabelRemoval::class,
            Label::class,
        ))
            ->setParameter('entryIds', $entryIds)
            ->setParameter('user', $userId)
            ->execute();
    }
}
