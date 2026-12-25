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
 * What rules do to labels. A label not set by hand always has the row of a rule that sets it.
 *
 * The lock order, for whoever writes both: the rules, then their rows on the entries, then the labels. Matching and
 * taking back follow it by the order of their statements, a move by calling lockForMove() first. A rule somebody else
 * may be changing is looked up in a query of its own: inside a DELETE, MySQL would lock it too late.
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
            $this->fetchLockedMatches($chunk);
        }
    }

    /**
     * Moves the rows of this user's rules from each source entry onto its target, where the rule covers the target's
     * feed, then drops the labels no rule sets any more, as where the reader took one off. Expects the labels and the
     * removal marks to have moved. Those were read as this transaction first saw them, but these statements see what
     * was stored since: so no match moves without its label, and no label stays without a rule.
     *
     * @param array<int, int> $targetByEntryId
     */
    public function moveToEntries(int $userId, array $targetByEntryId): void
    {
        foreach (array_chunk($targetByEntryId, self::MOVES_PER_STATEMENT, true) as $chunk) {
            $this->copyToEntries($userId, $chunk);
            $this->deleteAfterMove($userId, $chunk);
        }
        $this->deleteUnheldLabels($userId, self::collectEntryIds($targetByEntryId));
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
        $entryIdsByRuleId = [];
        foreach ($this->fetchLockedMatches($entryIds) as $match) {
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
     * Every match of the entries, of any rule and user.
     *
     * @param non-empty-list<int> $entryIds
     *
     * @return list<array{ruleId: int, entryId: int}>
     */
    private function fetchLockedMatches(array $entryIds): array
    {
        return self::fetchMatches(
            $this->createMatchQuery()
                ->where('stored.entry IN (:entryIds)')
                ->setParameter('entryIds', $entryIds)
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE),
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
            $matches = self::fetchMatches(
                $this->createMatchQuery()
                    ->where('stored.entry IN (:entryIds)')
                    ->setParameter('entryIds', $chunk)
                    ->getQuery(),
            );
            array_push($matchedIds, ...array_column($matches, 'entryId'));
        }
        sort($matchedIds);

        return array_values(array_unique($matchedIds));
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
     * Looks up this user's rules, which a move has locked, and not those of others: MySQL would lock them here. A rule
     * too new for this transaction to see is looked up as well, so that its label is not lost. By the index a move
     * locked: by the primary key, MySQL would wait for a match that waits for the move.
     *
     * @param list<int> $entryIds
     */
    private function deleteUnheldLabels(int $userId, array $entryIds): void
    {
        $ruleIds = $this->findRuleIds('rule.user = :user', ['user' => $userId]);
        $newestSeen = $this->findRuleIds(\sprintf('rule.id = (SELECT MAX(newest.id) FROM %s newest)', Rule::class), []);
        $connection = $this->entityManager->getConnection();
        $forcedIndex = DatabasePlatform::isMySql($connection) ? 'FORCE INDEX (idx_entry_label_rule_entry)' : '';
        foreach (array_chunk($entryIds, self::MOVES_PER_STATEMENT) as $chunk) {
            $connection->executeStatement(
                'DELETE FROM entry_label WHERE entry_id IN (:entryIds) AND by_hand = 0'
                . ' AND label_id IN (SELECT id FROM label WHERE user_id = :user)'
                . ' AND NOT EXISTS (SELECT 1 FROM entry_label_rule held ' . $forcedIndex
                . ' JOIN rule ON rule.id = held.rule_id'
                . ' WHERE held.entry_id = entry_label.entry_id AND rule.label_id = entry_label.label_id'
                . ' AND (held.rule_id IN (:ruleIds) OR held.rule_id > :newestSeenId))',
                [
                    'entryIds' => $chunk,
                    'user' => $userId,
                    'ruleIds' => $ruleIds,
                    'newestSeenId' => $newestSeen[0] ?? 0,
                ],
                ['entryIds' => ArrayParameterType::INTEGER, 'ruleIds' => ArrayParameterType::INTEGER],
            );
        }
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
