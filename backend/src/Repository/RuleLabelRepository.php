<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EntryLabel;
use App\Entity\EntryLabelRule;
use App\Entity\Rule;
use App\Service\Library\Rule\Model\RuleMatchModel;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * What rules do to labels. A label not set by hand always has the row of a rule that sets it. A writer that needs rule
 * locks takes them first; the rows of the rules come before the labels. Else MySQL can deadlock.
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
        $isNotTakenOff = 'NOT EXISTS (SELECT 1 FROM entry_label_removal removal'
            . ' WHERE removal.label_id = rule.label_id AND removal.entry_id = entry.id)';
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

        $entryIds = $this->findMatchedEntryIdsInFeeds($userId, $feedIds);
        if ($entryIds === []) {
            return;
        }

        $ruleIds = $this->findRuleIds('rule.user = :user', ['user' => $userId]);
        $this->entityManager->getConnection()->transactional(function () use ($userId, $ruleIds, $entryIds): void {
            foreach (array_chunk($entryIds, self::ID_CHUNK_SIZE) as $chunk) {
                $this->delete(
                    EntryLabelRule::class,
                    'stored.rule IN (:ruleIds) AND stored.entry IN (:entryIds)',
                    ['ruleIds' => $ruleIds, 'entryIds' => $chunk],
                );
                $this->deleteUnheldLabels($userId, $chunk);
            }
        });
    }

    /**
     * Runs in the caller's transaction. Expects the rule to have the label its rows were stored for.
     *
     * @param list<int> $keptFeedIds with none, all the rule did goes
     *
     * @return list<int> the entries the rule gave up, those that keep the label included
     */
    public function deleteForRule(int $ruleId, array $keptFeedIds): array
    {
        $delete = \sprintf('DELETE FROM %s stored', EntryLabel::class);

        return $this->giveUpLabels($delete, $ruleId, $keptFeedIds);
    }

    /**
     * As deleteForRule(), but a label no other rule sets stays, as one the reader set by hand.
     *
     * @return list<int> the entries the rule gave up
     */
    public function handOverToReader(int $ruleId): array
    {
        $handOver = \sprintf('UPDATE %s stored SET stored.byHand = true', EntryLabel::class);

        return $this->giveUpLabels($handOver, $ruleId, []);
    }

    /**
     * Clears the rows of every rule with the label and leaves the label itself to the caller, in one transaction.
     *
     * @param non-empty-list<int> $entryIds
     */
    public function deleteForLabel(int $labelId, array $entryIds): void
    {
        $ruleIds = $this->findRuleIds('rule.label = :label', ['label' => $labelId]);
        if ($ruleIds === []) {
            return;
        }

        $this->lockMatches($entryIds);
        $this->delete(
            EntryLabelRule::class,
            'stored.rule IN (:ruleIds) AND stored.entry IN (:entryIds)',
            ['ruleIds' => $ruleIds, 'entryIds' => $entryIds],
        );
    }

    /**
     * The first step of a move, so that it takes its locks in the order of this class: the reader's label rules, then
     * the matches of the sources and targets. SQLite lets one writer in at a time and needs none.
     *
     * @param array<int, int> $targetByEntryId
     */
    public function lockForMove(int $userId, array $targetByEntryId): void
    {
        $connection = $this->entityManager->getConnection();
        if (!DatabasePlatform::isMySql($connection)) {
            return;
        }
        // By the primary key, as RuleEditor does: by another index the two could deadlock.
        $connection->executeQuery(
            'SELECT id FROM rule FORCE INDEX (PRIMARY) WHERE id IN (:ruleIds) ORDER BY id FOR SHARE',
            ['ruleIds' => $this->findRuleIds('rule.user = :user AND rule.label IS NOT NULL', ['user' => $userId])],
            ['ruleIds' => ArrayParameterType::INTEGER],
        );
        $matchedIds = $this->findMatchedEntryIds(self::collectEntryIds($targetByEntryId));
        foreach (array_chunk($matchedIds, self::MOVES_PER_STATEMENT) as $chunk) {
            $this->lockMatches($chunk);
        }
    }

    /**
     * Moves the rows of this user's rules onto the targets whose feed they cover, once the labels and the removal
     * marks have moved. What another request stored since those were read is seen here: no row moves without its label,
     * and no label stays without a rule.
     *
     * @param array<int, int> $targetByEntryId
     */
    public function moveToEntries(int $userId, array $targetByEntryId): void
    {
        foreach (array_chunk($targetByEntryId, self::MOVES_PER_STATEMENT, true) as $chunk) {
            $this->copyToEntries($userId, $chunk);
            $this->deleteAfterMove($userId, $chunk);
        }
        foreach (array_chunk(self::collectEntryIds($targetByEntryId), self::MOVES_PER_STATEMENT) as $entryIds) {
            $this->deleteUnheldLabels($userId, $entryIds);
        }
    }

    /**
     * @param string $statement what happens to the labels only this rule set, up to the condition
     * @param list<int> $keptFeedIds
     *
     * @return list<int> the entries the rule gave up
     */
    private function giveUpLabels(string $statement, int $ruleId, array $keptFeedIds): array
    {
        $query = $this->entityManager->createQuery(\sprintf(
            '%s WHERE stored.label = (SELECT IDENTITY(rule.label) FROM %s rule WHERE rule.id = :rule)'
            . ' AND stored.entry IN (:entryIds) AND stored.byHand = false',
            $statement,
            Rule::class,
        ));
        $entryIds = $this->findEntryIds($ruleId, $keptFeedIds);
        foreach (array_chunk($entryIds, self::ID_CHUNK_SIZE) as $chunk) {
            $unsharedIds = $this->giveUpEntries($ruleId, $chunk);
            $query->execute(['rule' => $ruleId, 'entryIds' => $unsharedIds]);
        }

        return $entryIds;
    }

    /**
     * @param non-empty-list<int> $entryIds
     *
     * @return list<int> those no other rule sets the same label on
     */
    private function giveUpEntries(int $ruleId, array $entryIds): array
    {
        $sharedIds = $this->findEntryIdsLeftToOthers($ruleId, $entryIds);
        $this->delete(
            EntryLabelRule::class,
            'stored.rule = :rule AND stored.entry IN (:entryIds)',
            ['rule' => $ruleId, 'entryIds' => $entryIds],
        );

        return array_values(array_diff($entryIds, $sharedIds));
    }

    /**
     * The entries another rule sets the same label on; no match and no removal changes that while the rows are locked.
     * A rule this transaction cannot see yet counts too: better a label too many than one lost.
     *
     * @param non-empty-list<int> $entryIds
     *
     * @return list<int>
     */
    private function findEntryIdsLeftToOthers(int $ruleId, array $entryIds): array
    {
        $entryIdsByRuleId = [];
        foreach ($this->lockMatches($entryIds) as $match) {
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

    /**
     * Locks every match of the entries, of any rule and user.
     *
     * @param non-empty-list<int> $entryIds
     *
     * @return list<array{ruleId: int, entryId: int}>
     */
    private function lockMatches(array $entryIds): array
    {
        /** @var list<array{ruleId: int|string, entryId: int|string}> $rows */
        $rows = $this->createMatchQuery()
            ->where('stored.entry IN (:entryIds)')
            ->setParameter('entryIds', $entryIds)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getScalarResult();

        return array_map(
            static fn (array $row): array => ['ruleId' => (int) $row['ruleId'], 'entryId' => (int) $row['entryId']],
            $rows,
        );
    }

    /**
     * Without the entries that have no match, new copies above all: MySQL would lock the gap where every other reader's
     * next match goes.
     *
     * @param list<int> $entryIds
     *
     * @return list<int> lowest first
     */
    private function findMatchedEntryIds(array $entryIds): array
    {
        $matchedIds = [];
        foreach (array_chunk($entryIds, self::MOVES_PER_STATEMENT) as $chunk) {
            array_push($matchedIds, ...self::readIds(
                $this->createMatchQuery()
                    ->select('DISTINCT IDENTITY(stored.entry) AS entryId')
                    ->where('stored.entry IN (:entryIds)')
                    ->setParameter('entryIds', $chunk),
            ));
        }
        sort($matchedIds);

        return $matchedIds;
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
                . ' JOIN entry target ON target.id = %s WHERE source.entry_id IN (:sources) AND %s AND EXISTS'
                . ' (SELECT 1 FROM entry_label moved WHERE moved.label_id = rule.label_id'
                . ' AND moved.entry_id = target.id)',
                DatabasePlatform::insertIgnoreClause($connection),
                $target->expression,
                RuleMatchInsert::buildFeedCondition('target.feed_id'),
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
        $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM entry_label_rule WHERE entry_id IN (:entryIds)'
            . ' AND rule_id IN (SELECT id FROM rule WHERE user_id = :user)'
            . ' AND (entry_id IN (:sources) OR EXISTS (SELECT 1 FROM entry_label_removal removal'
            . ' JOIN rule marked ON marked.label_id = removal.label_id'
            . ' WHERE marked.id = entry_label_rule.rule_id AND removal.entry_id = entry_label_rule.entry_id))',
            [
                'entryIds' => self::collectEntryIds($targetByEntryId),
                'user' => $userId,
                'sources' => array_keys($targetByEntryId),
            ],
            ['entryIds' => ArrayParameterType::INTEGER, 'sources' => ArrayParameterType::INTEGER],
        );
    }

    /**
     * Deletes this user's rule labels that no match holds. Forced: by the primary key, MySQL would wait for a match
     * that waits for the locks taken by this index.
     *
     * @param non-empty-list<int> $entryIds
     */
    private function deleteUnheldLabels(int $userId, array $entryIds): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement(
            \sprintf(
                'DELETE FROM entry_label WHERE entry_id IN (:entryIds) AND by_hand = 0'
                . ' AND label_id IN (SELECT id FROM label WHERE user_id = :user)'
                . ' AND NOT EXISTS (SELECT 1 FROM entry_label_rule held %s JOIN rule ON rule.id = held.rule_id'
                . ' WHERE held.entry_id = entry_label.entry_id AND held.rule_id NOT IN (:otherRuleIds)'
                . ' AND rule.label_id = entry_label.label_id)',
                DatabasePlatform::isMySql($connection) ? 'FORCE INDEX (idx_entry_label_rule_entry)' : '',
            ),
            [
                'entryIds' => $entryIds,
                'user' => $userId,
                // Never empty: NOT IN () becomes NOT IN (NULL), which is true for no row.
                'otherRuleIds' => [0, ...$this->findRuleIdsOfOtherUsers($userId, $entryIds)],
            ],
            ['entryIds' => ArrayParameterType::INTEGER, 'otherRuleIds' => ArrayParameterType::INTEGER],
        );
    }

    /**
     * Left out of the DELETE, which would lock them. A rule not seen yet is missing here and so still counts there.
     *
     * @param non-empty-list<int> $entryIds
     *
     * @return list<int>
     */
    private function findRuleIdsOfOtherUsers(int $userId, array $entryIds): array
    {
        return self::readIds(
            $this->entityManager->createQueryBuilder()
                ->select('DISTINCT IDENTITY(stored.rule) AS ruleId')
                ->from(EntryLabelRule::class, 'stored')
                ->join('stored.rule', 'rule')
                ->where('stored.entry IN (:entryIds)')
                ->andWhere('rule.user <> :user')
                ->setParameter('entryIds', $entryIds)
                ->setParameter('user', $userId),
        );
    }

    /**
     * @param array<int, int> $targetByEntryId
     *
     * @return list<int> the sources and targets
     */
    private static function collectEntryIds(array $targetByEntryId): array
    {
        return array_values(array_unique([...array_keys($targetByEntryId), ...array_values($targetByEntryId)]));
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
     * @return list<int> lowest first
     */
    private function findMatchedEntryIdsInFeeds(int $userId, array $feedIds): array
    {
        $query = $this->createMatchQuery()
            ->select('DISTINCT IDENTITY(stored.entry) AS entryId')
            ->join('stored.rule', 'rule')
            ->join('stored.entry', 'entry')
            ->where('rule.user = :user')
            ->andWhere('entry.feed IN (:feedIds)')
            ->setParameter('user', $userId)
            ->setParameter('feedIds', $feedIds);

        return self::readIds($query);
    }

    private function createMatchQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(stored.rule) AS ruleId', 'IDENTITY(stored.entry) AS entryId')
            ->from(EntryLabelRule::class, 'stored')
            ->orderBy('stored.entry');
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

        return self::readIds($query);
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

        return self::readIds($query);
    }

    /** @return list<int> */
    private static function readIds(QueryBuilder $query): array
    {
        /** @var list<int|string> $ids */
        $ids = $query->getQuery()->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }
}
