<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EntryLabel;
use App\Entity\EntryLabelRule;
use App\Entity\Label;
use App\Entity\Rule;
use App\Service\Library\Rule\Model\RuleMatchModel;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;

/**
 * What rules do to labels. A label not set by hand always has the row of a rule that sets it. Storing and taking back
 * both reach the rule rows before the labels, and taking back looks other rules up in a query of its own: inside the
 * DELETE, MySQL would lock them. Done otherwise, two of these at once could deadlock.
 */
final readonly class RuleLabelRepository
{
    private const int ID_CHUNK_SIZE = 500;

    private const int MOVES_PER_STATEMENT = 1000;

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * Stores each match, and labels its entry, with the entry's own date, where the label is missing. The statements
     * themselves read the removals: one stored after the matching still counts.
     *
     * @param list<RuleMatchModel> $matches
     *
     * @return int the matches that were new
     */
    public function addForRules(array $matches): int
    {
        $isNotTakenOff = self::buildNotTakenOffCondition('entry.id');
        $ruleRows = RuleMatchInsert::into('entry_label_rule (rule_id, entry_id)', 'rule.id, entry.id', $isNotTakenOff);
        $labels = RuleMatchInsert::into(
            'entry_label (label_id, entry_id, labeled_at, by_hand)',
            'rule.label_id, entry.id, entry.effective_date, 0',
            $isNotTakenOff,
        );
        $connection = $this->entityManager->getConnection();

        return $connection->transactional(static function () use ($connection, $matches, $ruleRows, $labels): int {
            $stored = $ruleRows->store($connection, $matches);
            $labels->store($connection, $matches);

            return $stored;
        });
    }

    /** @param list<int> $entryIds */
    public function deleteForEntries(array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }

        $this->entityManager->getConnection()->transactional(function () use ($entryIds): void {
            $this->delete(EntryLabelRule::class, 'stored.entry IN (:entryIds)', ['entryIds' => $entryIds]);
            $this->delete(
                EntryLabel::class,
                'stored.entry IN (:entryIds) AND stored.byHand = false',
                ['entryIds' => $entryIds],
            );
        });
    }

    /** @param list<int> $feedIds */
    public function deleteInFeeds(int $userId, array $feedIds): void
    {
        if ($feedIds === []) {
            return;
        }

        $matches = $this->findMatchesInFeeds($userId, $feedIds);
        $ruleIds = array_values(array_unique(array_column($matches, 'ruleId')));
        $entryIds = array_values(array_unique(array_column($matches, 'entryId')));
        $this->entityManager->getConnection()->transactional(function () use ($userId, $ruleIds, $entryIds): void {
            foreach (array_chunk($entryIds, self::ID_CHUNK_SIZE) as $chunk) {
                $this->delete(
                    EntryLabelRule::class,
                    'stored.rule IN (:ruleIds) AND stored.entry IN (:entryIds)',
                    ['ruleIds' => $ruleIds, 'entryIds' => $chunk],
                );
                $this->delete(
                    EntryLabel::class,
                    \sprintf(
                        'stored.byHand = false AND stored.entry IN (:entryIds)'
                        . ' AND stored.label IN (SELECT label.id FROM %s label WHERE label.user = :user)',
                        Label::class,
                    ),
                    ['user' => $userId, 'entryIds' => $chunk],
                );
            }
        });
    }

    /**
     * Expects the rule to have the label its rows were stored for.
     *
     * @param list<int> $keptFeedIds with none, all the rule did goes
     *
     * @return list<int> the entries the rule gave up, those that keep the label included
     */
    public function deleteForRule(int $ruleId, array $keptFeedIds): array
    {
        $entryIds = $this->findEntryIds($ruleId, $keptFeedIds);
        $this->entityManager->getConnection()->transactional(function () use ($ruleId, $entryIds): void {
            foreach (array_chunk($entryIds, self::ID_CHUNK_SIZE) as $chunk) {
                $this->giveUpEntries($ruleId, $chunk);
            }
        });

        return $entryIds;
    }

    /**
     * Clears the rows of every rule with the label and leaves the label itself to the caller.
     *
     * @param list<int> $entryIds
     */
    public function deleteForLabel(int $labelId, array $entryIds): void
    {
        $this->delete(EntryLabelRule::class, 'stored.rule IN (:ruleIds) AND stored.entry IN (:entryIds)', [
            'ruleIds' => $this->findRuleIds('rule.label = :label', ['label' => $labelId]),
            'entryIds' => $entryIds,
        ]);
    }

    /**
     * Moves the rows of this user's rules from each source entry onto its target, where the rule covers the target's
     * feed and the reader did not take the label off. Expects the labels and the removal marks to have moved.
     *
     * @param array<int, int> $targetByEntryId
     */
    public function moveToEntries(int $userId, array $targetByEntryId): void
    {
        foreach (array_chunk($targetByEntryId, self::MOVES_PER_STATEMENT, true) as $chunk) {
            $this->copyToEntries($userId, $chunk);
            $this->deleteAfterMove($userId, $chunk);
        }
    }

    /** @param non-empty-list<int> $entryIds */
    private function giveUpEntries(int $ruleId, array $entryIds): void
    {
        $sharedIds = $this->findEntryIdsLeftToOthers($ruleId, $entryIds);
        $this->delete(
            EntryLabelRule::class,
            'stored.rule = :rule AND stored.entry IN (:entryIds)',
            ['rule' => $ruleId, 'entryIds' => $entryIds],
        );
        $this->delete(
            EntryLabel::class,
            \sprintf(
                'stored.label = (SELECT IDENTITY(rule.label) FROM %s rule WHERE rule.id = :rule)'
                . ' AND stored.entry IN (:entryIds) AND stored.byHand = false',
                Rule::class,
            ),
            ['rule' => $ruleId, 'entryIds' => array_values(array_diff($entryIds, $sharedIds))],
        );
    }

    /**
     * The entries another rule sets the same label on. Locks every rule row of the entries, so neither a match nor
     * another rule's removal changes the answer before this transaction ends. A rule too new for this transaction to
     * see counts as one with the label: better a label too many than one lost.
     *
     * @param non-empty-list<int> $entryIds
     *
     * @return list<int>
     */
    private function findEntryIdsLeftToOthers(int $ruleId, array $entryIds): array
    {
        $lockingQuery = $this->createMatchQuery()
            ->where('stored.entry IN (:entryIds)')
            ->setParameter('entryIds', $entryIds)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE);
        $entryIdsByRuleId = [];
        foreach (self::fetchMatches($lockingQuery) as $match) {
            $entryIdsByRuleId[$match['ruleId']][] = $match['entryId'];
        }
        $ruleIdsOfOtherLabels = $this->findRuleIds(
            \sprintf(
                'rule.id IN (:ruleIds) AND rule.label <> (SELECT IDENTITY(own.label) FROM %s own WHERE own.id = :own)',
                Rule::class,
            ),
            ['ruleIds' => array_keys($entryIdsByRuleId), 'own' => $ruleId],
        );

        return array_merge(
            ...array_values(array_diff_key($entryIdsByRuleId, array_flip([$ruleId, ...$ruleIdsOfOtherLabels]))),
        );
    }

    /** @param non-empty-array<int, int> $targetByEntryId */
    private function copyToEntries(int $userId, array $targetByEntryId): void
    {
        $connection = $this->entityManager->getConnection();
        $target = IdMappingSql::build('source.entry_id', $targetByEntryId);
        $connection->executeStatement(
            \sprintf(
                'INSERT %s INTO entry_label_rule (rule_id, entry_id) SELECT source.rule_id, target.id'
                . ' FROM entry_label_rule source JOIN rule ON rule.id = source.rule_id AND rule.user_id = :user'
                . ' JOIN entry target ON target.id = %s WHERE source.entry_id IN (:sources) AND %s AND %s',
                DatabasePlatform::insertIgnoreClause($connection),
                $target->expression,
                RuleMatchInsert::buildFeedCondition('target.feed_id'),
                self::buildNotTakenOffCondition('target.id'),
            ),
            ['sources' => array_keys($targetByEntryId), 'user' => $userId] + $target->parameters,
            ['sources' => ArrayParameterType::INTEGER] + $target->buildTypes(),
        );
    }

    /**
     * The rows of the sources, and those of targets the label was taken off. Native, as a DQL DELETE names its own
     * columns without the table and the subquery would compare its own.
     *
     * @param non-empty-array<int, int> $targetByEntryId
     */
    private function deleteAfterMove(int $userId, array $targetByEntryId): void
    {
        $sourceIds = array_keys($targetByEntryId);
        $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM entry_label_rule WHERE entry_id IN (:entryIds)'
            . ' AND rule_id IN (SELECT id FROM rule WHERE user_id = :user)'
            . ' AND (entry_id IN (:sources) OR EXISTS (SELECT 1 FROM entry_label_removal removal'
            . ' JOIN rule marked ON marked.label_id = removal.label_id'
            . ' WHERE marked.id = entry_label_rule.rule_id AND removal.entry_id = entry_label_rule.entry_id))',
            [
                'entryIds' => array_values(array_unique([...$sourceIds, ...array_values($targetByEntryId)])),
                'user' => $userId,
                'sources' => $sourceIds,
            ],
            ['entryIds' => ArrayParameterType::INTEGER, 'sources' => ArrayParameterType::INTEGER],
        );
    }

    private static function buildNotTakenOffCondition(string $entryId): string
    {
        return \sprintf(
            'NOT EXISTS (SELECT 1 FROM entry_label_removal removal'
            . ' WHERE removal.label_id = rule.label_id AND removal.entry_id = %s)',
            $entryId,
        );
    }

    /**
     * @param class-string<EntryLabel|EntryLabelRule> $class
     * @param array<string, int|list<int>> $parameters
     */
    private function delete(string $class, string $condition, array $parameters): void
    {
        $this->entityManager->createQuery(\sprintf('DELETE FROM %s stored WHERE %s', $class, $condition))
            ->execute($parameters);
    }

    /**
     * Read before the delete: with the feeds in its condition, MySQL would walk and lock every match of these rules.
     *
     * @param non-empty-list<int> $feedIds
     *
     * @return list<array{ruleId: int, entryId: int}> lowest entry id first
     */
    private function findMatchesInFeeds(int $userId, array $feedIds): array
    {
        $query = $this->createMatchQuery()
            ->join('stored.rule', 'rule')
            ->join('stored.entry', 'entry')
            ->where('rule.user = :user')
            ->andWhere('entry.feed IN (:feedIds)')
            ->setParameter('user', $userId)
            ->setParameter('feedIds', $feedIds);

        return self::fetchMatches($query->getQuery());
    }

    private function createMatchQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(stored.rule) AS ruleId', 'IDENTITY(stored.entry) AS entryId')
            ->from(EntryLabelRule::class, 'stored')
            ->orderBy('stored.entry');
    }

    /**
     * @param Query<mixed, mixed> $query
     *
     * @return list<array{ruleId: int, entryId: int}>
     */
    private static function fetchMatches(Query $query): array
    {
        /** @var list<array{ruleId: int|string, entryId: int|string}> $rows */
        $rows = $query->getScalarResult();

        return array_map(
            static fn (array $row): array => ['ruleId' => (int) $row['ruleId'], 'entryId' => (int) $row['entryId']],
            $rows,
        );
    }

    /**
     * @param array<string, int|list<int>> $parameters
     *
     * @return list<int>
     */
    private function findRuleIds(string $condition, array $parameters): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('rule.id AS id')
            ->from(Rule::class, 'rule')
            ->where($condition);
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value);
        }

        return self::fetchIds($query);
    }

    /**
     * @param list<int> $exceptFeedIds
     *
     * @return list<int> lowest first
     */
    private function findEntryIds(int $ruleId, array $exceptFeedIds): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(stored.entry) AS entryId')
            ->from(EntryLabelRule::class, 'stored')
            ->where('stored.rule = :rule')
            ->setParameter('rule', $ruleId)
            ->orderBy('entryId');
        if ($exceptFeedIds !== []) {
            $query->join('stored.entry', 'entry')
                ->andWhere('entry.feed NOT IN (:feedIds)')
                ->setParameter('feedIds', $exceptFeedIds);
        }

        return self::fetchIds($query);
    }

    /** @return list<int> */
    private static function fetchIds(QueryBuilder $query): array
    {
        /** @var list<int|string> $ids */
        $ids = $query->getQuery()->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }
}
