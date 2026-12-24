<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EntryLabel;
use App\Entity\Label;
use App\Service\Library\Label\Model\NamedLabelModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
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

    /** Attaches the label as the reader's own; a label a rule set becomes theirs and keeps its date. */
    public function attachByHand(int $labelId, int $entryId, \DateTimeImmutable $labeledAt): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeStatement(
            'INSERT INTO entry_label (label_id, entry_id, labeled_at, rule_id) VALUES (?, ?, ?, NULL) '
            . DatabasePlatform::buildUpsertClause($connection, ['label_id', 'entry_id'], ['rule_id']),
            [$labelId, $entryId, NaiveUtc::format($labeledAt)],
        );
    }

    /**
     * Takes the label off the entry, and off those of its copies where a rule set it.
     *
     * @param list<int> $copyIds the entry's own id included
     */
    public function removeWithCopies(int $labelId, int $entryId, array $copyIds): void
    {
        $this->getEntityManager()->createQuery(\sprintf(
            'DELETE FROM %s entryLabel WHERE entryLabel.label = :label AND entryLabel.entry IN (:copyIds)'
            . ' AND (entryLabel.entry = :entry OR entryLabel.rule IS NOT NULL)',
            EntryLabel::class,
        ))
            ->setParameter('label', $labelId)
            ->setParameter('entry', $entryId)
            ->setParameter('copyIds', $copyIds)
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
        $rows = $this->buildOwnLabelsQuery($userId, $entryIds)
            ->select(
                'entry.id AS entryId',
                'label.id AS id',
                'label.name AS name',
                'label.color AS color',
                'label.icon AS icon',
            )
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
     * @param list<int> $entryIds
     *
     * @return array<int, list<NamedLabelModel>> the user's own labels per entry, in the user's label order
     */
    public function findDatedLabelsByEntryIds(int $userId, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        /** @var list<array{entryId: int, name: string, labeledAt: \DateTimeImmutable}> $rows */
        $rows = $this->buildOwnLabelsQuery($userId, $entryIds)
            ->select('entry.id AS entryId', 'label.name AS name', 'entryLabel.labeledAt AS labeledAt')
            ->orderBy('label.position')
            ->addOrderBy('label.id')
            ->getQuery()
            ->getArrayResult();

        $byEntry = [];
        foreach ($rows as $row) {
            $byEntry[$row['entryId']][] = new NamedLabelModel($row['name'], $row['labeledAt']);
        }

        return $byEntry;
    }

    /**
     * Moves this user's labels, each with its date, from each source entry onto its target; other users' labels on a
     * source stay put. Two sources with one label leave the earlier date.
     *
     * @param array<int, int> $targetByEntryId
     */
    public function moveToEntries(int $userId, array $targetByEntryId): void
    {
        if ($targetByEntryId === []) {
            return;
        }

        $sourceIds = array_keys($targetByEntryId);
        $labeledAtByTargetId = [];
        foreach ($this->findDatedLabelsOldestFirst($userId, $sourceIds) as $row) {
            $labeledAtByTargetId[$targetByEntryId[$row['entryId']]][$row['labelId']] ??= $row['labeledAt'];
        }
        $this->addMissing($labeledAtByTargetId);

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
     * Attaches each label to its entry; a pair already stored keeps its date.
     *
     * @param array<int, array<int, \DateTimeImmutable>> $labeledAtByEntryId the dates by entry id, then label id
     */
    public function addMissing(array $labeledAtByEntryId): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $insertIgnore = DatabasePlatform::insertIgnoreClause($connection);
        $chunks = array_chunk(self::buildInsertRows($labeledAtByEntryId), self::INSERT_CHUNK_SIZE);
        $connection->transactional(static function () use ($connection, $insertIgnore, $chunks): void {
            foreach ($chunks as $rows) {
                $connection->executeStatement(
                    sprintf(
                        'INSERT %s INTO entry_label (label_id, entry_id, labeled_at) VALUES %s',
                        $insertIgnore,
                        implode(', ', array_fill(0, \count($rows), '(?, ?, ?)')),
                    ),
                    array_merge(...$rows),
                );
            }
        });
    }

    /**
     * @param array<int, array<int, \DateTimeImmutable>> $labeledAtByEntryId
     *
     * @return list<array{int, int, string}> label id, entry id, stored date
     */
    private static function buildInsertRows(array $labeledAtByEntryId): array
    {
        $rows = [];
        foreach ($labeledAtByEntryId as $entryId => $labeledAtByLabelId) {
            foreach ($labeledAtByLabelId as $labelId => $labeledAt) {
                $rows[] = [$labelId, $entryId, NaiveUtc::format($labeledAt)];
            }
        }

        return $rows;
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<array{entryId: int, labelId: int, labeledAt: \DateTimeImmutable}>
     */
    private function findDatedLabelsOldestFirst(int $userId, array $entryIds): array
    {
        /** @var list<array{entryId: int, labelId: int, labeledAt: \DateTimeImmutable}> $rows */
        $rows = $this->buildOwnLabelsQuery($userId, $entryIds)
            ->select('entry.id AS entryId', 'label.id AS labelId', 'entryLabel.labeledAt AS labeledAt')
            ->orderBy('entryLabel.labeledAt')
            ->getQuery()
            ->getArrayResult();

        return $rows;
    }

    /** @param list<int> $entryIds */
    private function buildOwnLabelsQuery(int $userId, array $entryIds): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->from(EntryLabel::class, 'entryLabel')
            ->join('entryLabel.label', 'label')
            ->join('entryLabel.entry', 'entry')
            ->where('entryLabel.entry IN (:entryIds)')
            ->andWhere('label.user = :user')
            ->setParameter('entryIds', $entryIds)
            ->setParameter('user', $userId);
    }
}
