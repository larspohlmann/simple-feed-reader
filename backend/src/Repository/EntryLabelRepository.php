<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\Label;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EntryLabel>
 */
final class EntryLabelRepository extends ServiceEntityRepository
{
    private const int INSERT_CHUNK_SIZE = 500;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EntryLabel::class);
    }

    public function removeFor(Label $label, Entry $entry): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->delete(EntryLabel::class, 'entryLabel')
            ->where('entryLabel.label = :label')
            ->andWhere('entryLabel.entry = :entry')
            ->setParameter('label', $label)
            ->setParameter('entry', $entry)
            ->getQuery()
            ->execute();
    }

    /**
     * @param list<int> $entryIds
     *
     * @return array<int, list<array{id: int, name: string, color: ?string, icon: ?string}>>
     *     the user's own labels per entry, in the user's label order
     */
    public function findLabelsByEntryIds(int $userId, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        /** @var list<array{entryId: int, id: int, name: string, color: ?string, icon: ?string}> $rows */
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select(
                'entry.id AS entryId',
                'label.id AS id',
                'label.name AS name',
                'label.color AS color',
                'label.icon AS icon',
            )
            ->from(EntryLabel::class, 'entryLabel')
            ->join('entryLabel.label', 'label')
            ->join('entryLabel.entry', 'entry')
            ->where('entryLabel.entry IN (:entryIds)')
            ->andWhere('label.user = :user')
            ->setParameter('entryIds', $entryIds)
            ->setParameter('user', $userId)
            ->orderBy('label.position')
            ->addOrderBy('label.id')
            ->getQuery()
            ->getArrayResult();

        $byEntry = [];
        foreach ($rows as $row) {
            $byEntry[$row['entryId']][] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'color' => $row['color'],
                'icon' => $row['icon'],
            ];
        }

        return $byEntry;
    }

    /**
     * Moves this user's labels from each source entry onto its target; other users' labels on a source stay put.
     *
     * @param array<int, int> $targetByEntryId
     */
    public function moveToEntries(int $userId, array $targetByEntryId): void
    {
        if ($targetByEntryId === []) {
            return;
        }

        $sourceIds = array_keys($targetByEntryId);
        $labelIdsByTargetId = [];
        foreach ($this->labelIdPairsOn($userId, $sourceIds) as ['entryId' => $entryId, 'labelId' => $labelId]) {
            $labelIdsByTargetId[$targetByEntryId[$entryId]][] = $labelId;
        }
        $this->addMissing($labelIdsByTargetId);

        $this->getEntityManager()->createQuery(sprintf(
            'DELETE FROM %s entryLabel WHERE entryLabel.entry IN (:entryIds) '
            . 'AND entryLabel.label IN (SELECT label.id FROM %s label WHERE label.user = :user)',
            EntryLabel::class,
            Label::class,
        ))
            ->setParameter('entryIds', $sourceIds)
            ->setParameter('user', $userId)
            ->execute();
    }

    public function deleteForUser(int $userId): void
    {
        $this->getEntityManager()->createQuery(sprintf(
            'DELETE FROM %s entryLabel '
            . 'WHERE entryLabel.label IN (SELECT label.id FROM %s label WHERE label.user = :user)',
            EntryLabel::class,
            Label::class,
        ))
            ->setParameter('user', $userId)
            ->execute();
    }

    /**
     * Attaches each label to its entry, skipping a pair already stored or repeated.
     *
     * @param array<int, list<int>> $labelIdsByEntryId
     */
    public function addMissing(array $labelIdsByEntryId): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $insertIgnore = DatabasePlatform::insertIgnoreClause($connection);
        $chunks = array_chunk(self::collectPairs($labelIdsByEntryId), self::INSERT_CHUNK_SIZE);
        $connection->transactional(static function () use ($connection, $insertIgnore, $chunks): void {
            foreach ($chunks as $pairs) {
                $connection->executeStatement(
                    sprintf(
                        'INSERT %s INTO entry_label (label_id, entry_id) VALUES %s',
                        $insertIgnore,
                        implode(', ', array_fill(0, \count($pairs), '(?, ?)')),
                    ),
                    array_merge(...$pairs),
                );
            }
        });
    }

    /**
     * @param array<int, list<int>> $labelIdsByEntryId
     *
     * @return list<array{int, int}> each distinct (label id, entry id) pair
     */
    private static function collectPairs(array $labelIdsByEntryId): array
    {
        $pairs = [];
        foreach ($labelIdsByEntryId as $entryId => $labelIds) {
            foreach (array_unique($labelIds) as $labelId) {
                $pairs[] = [$labelId, $entryId];
            }
        }

        return $pairs;
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<array{entryId: int, labelId: int}>
     */
    private function labelIdPairsOn(int $userId, array $entryIds): array
    {
        /** @var list<array{entryId: int|string, labelId: int|string}> $rows */
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(entryLabel.entry) AS entryId', 'label.id AS labelId')
            ->from(EntryLabel::class, 'entryLabel')
            ->join('entryLabel.label', 'label')
            ->where('entryLabel.entry IN (:entryIds)')
            ->andWhere('label.user = :user')
            ->setParameter('entryIds', $entryIds)
            ->setParameter('user', $userId)
            ->getQuery()
            ->getScalarResult();

        return array_map(
            static fn (array $row): array => ['entryId' => (int) $row['entryId'], 'labelId' => (int) $row['labelId']],
            $rows,
        );
    }
}
