<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\Label;
use App\Service\Library\Label\Model\NamedLabelModel;
use App\Service\Library\Rule\Model\RuleMatchModel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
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
     * Attaches each label as the reader's own. A pair already stored keeps its date, and a label a rule set becomes
     * theirs.
     *
     * @param array<int, array<int, \DateTimeImmutable>> $labeledAtByEntryId the dates by entry id, then label id
     */
    public function attachByHand(array $labeledAtByEntryId): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $takeOver = DatabasePlatform::buildUpsertClause($connection, ['label_id', 'entry_id'], ['rule_id']);
        $chunks = array_chunk(self::buildInsertRows($labeledAtByEntryId), self::INSERT_CHUNK_SIZE);
        $connection->transactional(static function () use ($connection, $takeOver, $chunks): void {
            foreach ($chunks as $rows) {
                $connection->executeStatement(
                    sprintf(
                        'INSERT INTO entry_label (label_id, entry_id, labeled_at, rule_id) VALUES %s %s',
                        implode(', ', array_fill(0, \count($rows), '(?, ?, ?, NULL)')),
                        $takeOver,
                    ),
                    array_merge(...$rows),
                );
            }
        });
    }

    /**
     * Labels each matched entry in its rule's name, with the entry's own date. A pair already labelled keeps its row,
     * and a rule that is gone or sets another label by now adds none.
     *
     * @param list<RuleMatchModel> $matches for an entry, each user's lowest rule id first
     *
     * @return int the rows written
     */
    public function addForRules(array $matches): int
    {
        return array_sum(array_map($this->addChunkForRules(...), array_chunk($matches, self::INSERT_CHUNK_SIZE)));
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
        $this->attachByHand($labeledAtByTargetId);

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

    /**
     * The statement itself reads the removals: one stored after the matching still counts. On MySQL it locks the rules
     * it reads, and by any index but the primary key it would deadlock with RuleEditor, which locks the row first.
     *
     * @param non-empty-list<RuleMatchModel> $matches
     */
    private function addChunkForRules(array $matches): int
    {
        $matchesByRuleId = [];
        foreach ($matches as $match) {
            $matchesByRuleId[$match->rule->id][] = $match;
        }
        $conditions = [];
        $parameters = [array_keys($matchesByRuleId), array_values(array_unique(array_column($matches, 'entryId')))];
        $types = [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER];
        foreach ($matchesByRuleId as $ruleId => $matchesOfRule) {
            $conditions[] = '(rule.id = ? AND rule.label_id = ? AND entry.id IN (?))';
            array_push($parameters, $ruleId, $matchesOfRule[0]->rule->labelId, array_column($matchesOfRule, 'entryId'));
            array_push($types, ParameterType::INTEGER, ParameterType::INTEGER, ArrayParameterType::INTEGER);
        }
        $connection = $this->getEntityManager()->getConnection();

        return (int) $connection->executeStatement(\sprintf(
            'INSERT %s INTO entry_label (label_id, entry_id, labeled_at, rule_id)'
            . ' SELECT rule.label_id, entry.id, entry.effective_date, rule.id FROM rule %s'
            . ' JOIN entry ON rule.id IN (?) AND entry.id IN (?)'
            . ' WHERE (%s) AND NOT EXISTS (SELECT 1 FROM entry_label_removal removal'
            . ' WHERE removal.label_id = rule.label_id AND removal.entry_id = entry.id)'
            . ' ORDER BY entry.id, rule.id',
            DatabasePlatform::insertIgnoreClause($connection),
            DatabasePlatform::isMySql($connection) ? 'FORCE INDEX (PRIMARY)' : '',
            implode(' OR ', $conditions),
        ), $parameters, $types);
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
