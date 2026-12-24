<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\BulkInsert;
use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\Label;
use App\Service\Library\Label\Model\NamedLabelModel;
use App\Service\Library\Rule\Model\RuleMatchModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EntryLabel>
 */
final class EntryLabelRepository extends ServiceEntityRepository
{
    private const int INSERT_CHUNK_SIZE = 500;

    private const int ID_CHUNK_SIZE = 500;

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

    /**
     * Labels each matched entry in its rule's name, with the entry's own date. The statement itself reads the removals:
     * one stored after the matching still counts.
     *
     * @param list<RuleMatchModel> $matches for an entry, each user's lowest rule id first
     *
     * @return int the rows written
     */
    public function addForRules(array $matches): int
    {
        return RuleMatchInsert::into(
            'entry_label (label_id, entry_id, labeled_at, rule_id)',
            'rule.label_id, entry.id, entry.effective_date, rule.id',
            'NOT EXISTS (SELECT 1 FROM entry_label_removal removal'
            . ' WHERE removal.label_id = rule.label_id AND removal.entry_id = entry.id)',
        )->store($this->getEntityManager()->getConnection(), $matches);
    }

    /** @param list<int> $entryIds */
    public function deleteRuleLabelsOfEntries(array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }

        $this->getEntityManager()->createQuery(\sprintf(
            'DELETE FROM %s entryLabel WHERE entryLabel.entry IN (:entryIds) AND entryLabel.rule IS NOT NULL',
            EntryLabel::class,
        ))
            ->setParameter('entryIds', $entryIds)
            ->execute();
    }

    /** @param list<int> $feedIds */
    public function deleteRuleLabelsInFeeds(int $userId, array $feedIds): void
    {
        if ($feedIds === []) {
            return;
        }

        $this->getEntityManager()->createQuery(\sprintf(
            'DELETE FROM %s entryLabel WHERE entryLabel.rule IS NOT NULL'
            . ' AND entryLabel.label IN (SELECT label.id FROM %s label WHERE label.user = :user)'
            . ' AND entryLabel.entry IN (SELECT entry.id FROM %s entry WHERE entry.feed IN (:feedIds))',
            EntryLabel::class,
            Label::class,
            Entry::class,
        ))
            ->setParameter('user', $userId)
            ->setParameter('feedIds', $feedIds)
            ->execute();
    }

    /**
     * @param list<int> $keptFeedIds with none, all the rule's labels go
     *
     * @return list<int> the entries it took the label off
     */
    public function deleteForRule(int $ruleId, array $keptFeedIds): array
    {
        $entryIds = $this->findRuleEntryIds($ruleId, $keptFeedIds);
        $delete = $this->getEntityManager()->createQuery(\sprintf(
            'DELETE FROM %s entryLabel WHERE entryLabel.rule = :rule AND entryLabel.entry IN (:entryIds)',
            EntryLabel::class,
        ))->setParameter('rule', $ruleId);
        foreach (array_chunk($entryIds, self::ID_CHUNK_SIZE) as $chunk) {
            $delete->setParameter('entryIds', $chunk)->execute();
        }

        return $entryIds;
    }

    /**
     * Takes the label off the entry, and off those of its copies where a rule set it.
     *
     * @param list<int> $copyIds the entry's own id included
     *
     * @return list<int> the entries it took the label off, lowest id first
     */
    public function removeWithCopies(int $labelId, int $entryId, array $copyIds): array
    {
        $condition = 'entryLabel.label = :label AND entryLabel.entry IN (:copyIds)'
            . ' AND (entryLabel.entry = :entry OR entryLabel.rule IS NOT NULL)';
        $parameters = ['label' => $labelId, 'copyIds' => $copyIds, 'entry' => $entryId];
        $entityManager = $this->getEntityManager();
        /** @var list<int|string> $labelledIds */
        $labelledIds = $entityManager->createQuery(\sprintf(
            'SELECT IDENTITY(entryLabel.entry) AS entryId FROM %s entryLabel WHERE %s ORDER BY entryId',
            EntryLabel::class,
            $condition,
        ))->setParameters($parameters)->getSingleColumnResult();
        $entityManager->createQuery(\sprintf('DELETE FROM %s entryLabel WHERE %s', EntryLabel::class, $condition))
            ->execute($parameters);

        return array_map(intval(...), $labelledIds);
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
     * @return array<int, list<NamedLabelModel>> the labels the user set by hand per entry, in the user's label order
     */
    public function findHandLabelsByEntryIds(int $userId, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        /** @var list<array{entryId: int, name: string, labeledAt: \DateTimeImmutable}> $rows */
        $rows = $this->buildOwnLabelsQuery($userId, $entryIds)
            ->select('entry.id AS entryId', 'label.name AS name', 'entryLabel.labeledAt AS labeledAt')
            ->andWhere('entryLabel.rule IS NULL')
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
     * the target's row; one a rule set goes only where the target has no row and the reader did not take it off.
     * Expects the removal marks to be on the targets already.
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
            $byRule[] = [...$row, $label['coveringRuleId']];
        }
        $this->storeByHand($byHand);
        $this->storeMissing($byRule);
        $this->deleteTakenOffRuleLabels($userId, array_values(array_unique($targetByEntryId)));
        $this->deleteOfUser($userId, array_keys($targetByEntryId));
    }

    /**
     * Of labels that meet on one target the first is kept: one whose rule covers the target's feed, then the oldest.
     *
     * @param array<int, int> $targetByEntryId
     *
     * @return list<array{labelId: int, targetId: int, labeledAt: string, isByHand: int, coveringRuleId: ?int}>
     */
    private function findMovingLabels(int $userId, array $targetByEntryId): array
    {
        $labels = [];
        foreach (array_chunk($targetByEntryId, self::ID_CHUNK_SIZE, true) as $chunk) {
            array_push($labels, ...$this->findMovingLabelsOfChunk($userId, $chunk));
        }
        usort($labels, static fn (array $left, array $right): int => [
            null === $left['coveringRuleId'], $left['labeledAt'], $left['coveringRuleId'],
        ] <=> [
            null === $right['coveringRuleId'], $right['labeledAt'], $right['coveringRuleId'],
        ]);

        return $labels;
    }

    /**
     * @param non-empty-array<int, int> $targetByEntryId
     *
     * @return list<array{labelId: int, targetId: int, labeledAt: string, isByHand: int, coveringRuleId: ?int}>
     */
    private function findMovingLabelsOfChunk(int $userId, array $targetByEntryId): array
    {
        $target = IdMappingSql::build('source.entry_id', $targetByEntryId);
        /** @var list<array{labelId: int, targetId: int, labeledAt: string, isByHand: int, coveringRuleId: ?int}> $labels */
        $labels = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT source.label_id AS labelId, target.id AS targetId, source.labeled_at AS labeledAt,'
            . ' source.rule_id IS NULL AS isByHand, rule.id AS coveringRuleId'
            . ' FROM entry_label source'
            . ' JOIN label ON label.id = source.label_id AND label.user_id = :user'
            . ' JOIN entry target ON target.id = ' . $target->expression
            . ' LEFT JOIN rule ON rule.id = source.rule_id'
            . ' AND ' . RuleMatchInsert::buildFeedCondition('target.feed_id')
            . ' WHERE source.entry_id IN (:sources) AND (source.rule_id IS NULL OR NOT EXISTS ('
            . 'SELECT 1 FROM entry_label_removal removal'
            . ' WHERE removal.label_id = source.label_id AND removal.entry_id = target.id))',
            ['user' => $userId, 'sources' => array_keys($targetByEntryId)] + $target->parameters,
            ['sources' => ArrayParameterType::INTEGER] + $target->buildTypes(),
        );

        return $labels;
    }

    /**
     * A pair already stored by hand keeps its date; a rule's row becomes the reader's own, with the incoming date. The
     * date comes first in the clause: MySQL would otherwise decide it on the cleared rule.
     *
     * @param list<array{int, int, string}> $rows label id, entry id, stored date
     */
    private function storeByHand(array $rows): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $takeOver = sprintf(
            '%s labeled_at = CASE WHEN rule_id IS NULL THEN labeled_at ELSE %s END, rule_id = NULL',
            DatabasePlatform::buildConflictClause($connection, ['label_id', 'entry_id']),
            DatabasePlatform::buildIncomingValue($connection, 'labeled_at'),
        );
        $connection->transactional(static function () use ($connection, $takeOver, $rows): void {
            foreach (array_chunk($rows, self::INSERT_CHUNK_SIZE) as $chunk) {
                $connection->executeStatement(
                    sprintf(
                        'INSERT INTO entry_label (label_id, entry_id, labeled_at, rule_id) VALUES %s %s',
                        implode(', ', array_fill(0, \count($chunk), '(?, ?, ?, NULL)')),
                        $takeOver,
                    ),
                    array_merge(...$chunk),
                );
            }
        });
    }

    /** @param list<array{int, int, string, ?int}> $rows label id, entry id, stored date, rule id */
    private function storeMissing(array $rows): void
    {
        $connection = $this->getEntityManager()->getConnection();
        BulkInsert::into(
            sprintf(
                'INSERT %s INTO entry_label (label_id, entry_id, labeled_at, rule_id)',
                DatabasePlatform::insertIgnoreClause($connection),
            ),
            self::INSERT_CHUNK_SIZE,
        )->rows($connection, $rows);
    }

    /**
     * Native, as a DQL DELETE names its own columns without the table and the subquery would compare its own.
     *
     * @param list<int> $entryIds
     */
    private function deleteTakenOffRuleLabels(int $userId, array $entryIds): void
    {
        foreach (array_chunk($entryIds, self::ID_CHUNK_SIZE) as $chunk) {
            $this->getEntityManager()->getConnection()->executeStatement(
                'DELETE FROM entry_label WHERE entry_id IN (:entryIds) AND rule_id IS NOT NULL'
                . ' AND label_id IN (SELECT id FROM label WHERE user_id = :user)'
                . ' AND EXISTS (SELECT 1 FROM entry_label_removal removal'
                . ' WHERE removal.label_id = entry_label.label_id AND removal.entry_id = entry_label.entry_id)',
                ['entryIds' => $chunk, 'user' => $userId],
                ['entryIds' => ArrayParameterType::INTEGER],
            );
        }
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
        foreach (array_chunk($entryIds, self::ID_CHUNK_SIZE) as $chunk) {
            $delete->setParameter('entryIds', $chunk)->execute();
        }
    }

    /**
     * @param list<int> $exceptFeedIds
     *
     * @return list<int> lowest first
     */
    private function findRuleEntryIds(int $ruleId, array $exceptFeedIds): array
    {
        $query = $this->createQueryBuilder('entryLabel')
            ->select('IDENTITY(entryLabel.entry) AS entryId')
            ->where('entryLabel.rule = :rule')
            ->setParameter('rule', $ruleId)
            ->orderBy('entryId');
        if ($exceptFeedIds !== []) {
            $query->join('entryLabel.entry', 'entry')
                ->andWhere('entry.feed NOT IN (:feedIds)')
                ->setParameter('feedIds', $exceptFeedIds);
        }
        /** @var list<int|string> $entryIds */
        $entryIds = $query->getQuery()->getSingleColumnResult();

        return array_map(intval(...), $entryIds);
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
