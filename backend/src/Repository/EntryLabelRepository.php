<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\BulkInsert;
use App\Entity\EntryLabel;
use App\Entity\Label;
use App\Service\Library\Label\Model\NamedLabelModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EntryLabel>
 */
final class EntryLabelRepository extends ServiceEntityRepository
{
    private const int CHUNK_SIZE = 1000;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EntryLabel::class);
    }

    /**
     * Attaches each label as the reader's own. One they set by hand before keeps its date; one a rule set becomes
     * theirs and takes the date given here.
     *
     * @param array<int, array<int, \DateTimeImmutable>> $labeledAtByEntryId the dates by entry id, then label id
     */
    public function attachByHand(array $labeledAtByEntryId): void
    {
        $this->storeByHand(self::buildInsertRows($labeledAtByEntryId));
    }

    public function hasShortLabeledByHand(int $labelId): bool
    {
        $rows = $this->createQueryBuilder('entryLabel')
            ->select('IDENTITY(entryLabel.entry) AS entryId')
            ->join('entryLabel.entry', 'entry')
            ->where('entryLabel.label = :label')
            ->andWhere('entryLabel.byHand = true')
            ->andWhere('entry.location.isShort = true')
            ->setParameter('label', $labelId)
            ->setMaxResults(1)
            ->getQuery()
            ->getScalarResult();

        return [] !== $rows;
    }

    /**
     * Takes the label off the entry, and off those of its copies where a rule set it. Runs in a transaction: the rows
     * are read as they are now, not as the transaction first saw them.
     *
     * @param list<int> $copyIds the entry's own id included
     *
     * @return list<int> the entries it took the label off, lowest id first
     */
    public function removeWithCopies(int $labelId, int $entryId, array $copyIds): array
    {
        $condition = 'entryLabel.label = :label AND entryLabel.entry IN (:copyIds)'
            . ' AND (entryLabel.entry = :entry OR entryLabel.byHand = false)';
        $parameters = ['label' => $labelId, 'copyIds' => $copyIds, 'entry' => $entryId];
        $entityManager = $this->getEntityManager();
        /** @var list<int|string> $labelledIds */
        $labelledIds = $entityManager->createQuery(\sprintf(
            'SELECT IDENTITY(entryLabel.entry) AS entryId FROM %s entryLabel WHERE %s ORDER BY entryId',
            EntryLabel::class,
            $condition,
        ))->setParameters($parameters)->setLockMode(LockMode::PESSIMISTIC_WRITE)->getSingleColumnResult();
        $entityManager->createQuery(\sprintf('DELETE FROM %s entryLabel WHERE %s', EntryLabel::class, $condition))
            ->execute($parameters);

        return array_map(intval(...), $labelledIds);
    }

    /**
     * @param list<int> $entryIds
     *
     * @return array<int, list<array{id: int, name: string, color: ?string, icon: ?string}>>
     *     the user's own labels per entry, in the order of Labels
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
     * @return array<int, list<NamedLabelModel>> the labels the user set by hand per entry, in the order of Labels
     */
    public function findHandLabelsByEntryIds(int $userId, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        /** @var list<array{entryId: int, name: string, labeledAt: \DateTimeImmutable}> $rows */
        $rows = $this->buildOwnLabelsQuery($userId, $entryIds)
            ->select('entry.id AS entryId', 'label.name AS name', 'entryLabel.labeledAt AS labeledAt')
            ->andWhere('entryLabel.byHand = true')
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
     * Moves this user's labels, each with its date, from each source entry onto its target. One set by hand wins over
     * the target's row; one a rule set goes only where the target has no row and the reader did not take it off, as the
     * reader's own where none of its rules covers the target's feed. Expects the removal marks to be on the targets
     * already, and the rule rows still on the sources. RuleLabelRepository::moveToEntries() has to follow.
     *
     * @param array<int, int> $targetByEntryId
     */
    public function moveToEntries(int $userId, array $targetByEntryId): void
    {
        [$byHand, $byRule] = [[], []];
        foreach ($this->findMovingLabels($userId, $targetByEntryId) as $label) {
            $row = [$label['labelId'], $label['targetId'], $label['labeledAt']];
            if ($label['isByHand']) {
                $byHand[] = $row;
                continue;
            }
            $byRule[] = [...$row, $label['losesItsRules']];
        }
        $this->storeByHand($byHand);
        $this->storeMissing($byRule);
        $this->deleteOfUser($userId, array_keys($targetByEntryId));
    }

    /**
     * Of labels that meet on one target the first is kept: one with a rule that covers the target's feed, then the
     * oldest.
     *
     * @param array<int, int> $targetByEntryId
     *
     * @return list<array{labelId: int, targetId: int, labeledAt: string, isByHand: int, losesItsRules: int}>
     */
    private function findMovingLabels(int $userId, array $targetByEntryId): array
    {
        $labels = [];
        foreach (array_chunk($targetByEntryId, self::CHUNK_SIZE, true) as $chunk) {
            array_push($labels, ...$this->findMovingLabelsOfChunk($userId, $chunk));
        }
        usort($labels, static fn (array $left, array $right): int
            => [$left['losesItsRules'], $left['labeledAt']] <=> [$right['losesItsRules'], $right['labeledAt']]);

        return $labels;
    }

    /**
     * @param non-empty-array<int, int> $targetByEntryId
     *
     * @return list<array{labelId: int, targetId: int, labeledAt: string, isByHand: int, losesItsRules: int}>
     */
    private function findMovingLabelsOfChunk(int $userId, array $targetByEntryId): array
    {
        $target = IdMappingSql::build('source.entry_id', $targetByEntryId);
        /** @var list<array{labelId: int, targetId: int, labeledAt: string, isByHand: int, losesItsRules: int}> $labels */
        $labels = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT source.label_id AS labelId, target.id AS targetId, source.labeled_at AS labeledAt,'
            . ' source.by_hand AS isByHand,'
            . ' CASE WHEN source.by_hand = 1 OR EXISTS (SELECT 1 FROM entry_label_rule held'
            . ' JOIN rule ON rule.id = held.rule_id AND rule.label_id = source.label_id'
            . ' WHERE held.entry_id = source.entry_id'
            . ' AND ' . RuleMatchInsert::buildFeedCondition('target.feed_id') . ') THEN 0 ELSE 1 END AS losesItsRules'
            . ' FROM entry_label source'
            . ' JOIN label ON label.id = source.label_id AND label.user_id = :user'
            . ' JOIN entry target ON target.id = ' . $target->expression
            . ' WHERE source.entry_id IN (:sources) AND (source.by_hand = 1 OR NOT EXISTS ('
            . 'SELECT 1 FROM entry_label_removal removal'
            . ' WHERE removal.label_id = source.label_id AND removal.entry_id = target.id))',
            ['user' => $userId, 'sources' => array_keys($targetByEntryId)] + $target->parameters,
            ['sources' => ArrayParameterType::INTEGER] + $target->buildTypes(),
        );

        return $labels;
    }

    /**
     * A pair already stored by hand keeps its date; a rule's row becomes the reader's own, with the incoming date. The
     * date comes first in the clause: MySQL would otherwise decide it on the new flag.
     *
     * @param list<array{int, int, string}> $rows label id, entry id, stored date
     */
    private function storeByHand(array $rows): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $takeOver = sprintf(
            '%s labeled_at = CASE WHEN by_hand = 1 THEN labeled_at ELSE %s END, by_hand = 1',
            DatabasePlatform::buildConflictClause($connection, ['label_id', 'entry_id']),
            DatabasePlatform::buildIncomingValue($connection, 'labeled_at'),
        );
        $insert = BulkInsert::into(
            'INSERT INTO entry_label (label_id, entry_id, labeled_at, by_hand)',
            self::CHUNK_SIZE,
            $takeOver,
        );
        $handRows = array_map(static fn (array $row): array => [...$row, 1], $rows);
        $connection->transactional(static fn (): int => $insert->rows($connection, $handRows));
    }

    /** @param list<array{int, int, string, int}> $rows label id, entry id, stored date, by hand */
    private function storeMissing(array $rows): void
    {
        $connection = $this->getEntityManager()->getConnection();
        BulkInsert::into(
            sprintf(
                'INSERT %s INTO entry_label (label_id, entry_id, labeled_at, by_hand)',
                DatabasePlatform::insertIgnoreClause($connection),
            ),
            self::CHUNK_SIZE,
        )->rows($connection, $rows);
    }

    /** @param list<int> $entryIds */
    private function deleteOfUser(int $userId, array $entryIds): void
    {
        $delete = $this->getEntityManager()->createQuery(sprintf(
            'DELETE FROM %s entryLabel WHERE entryLabel.entry IN (:entryIds) '
            . 'AND entryLabel.label IN (SELECT label.id FROM %s label WHERE label.user = :user)',
            EntryLabel::class,
            Label::class,
        ))->setParameter('user', $userId);
        foreach (array_chunk($entryIds, self::CHUNK_SIZE) as $chunk) {
            $delete->setParameter('entryIds', $chunk)->execute();
        }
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
