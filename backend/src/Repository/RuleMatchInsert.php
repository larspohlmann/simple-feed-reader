<?php

declare(strict_types=1);

namespace App\Repository;

use App\Service\Library\Rule\Model\RuleMatchModel;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Stores matches in a rule action's own table, each only while the stored rule still has the definition it matched
 * with and covers the entry's feed. A pair already stored keeps its row, and of two rules in one call the lowest id
 * wins.
 */
final readonly class RuleMatchInsert
{
    private const int MATCHES_PER_STATEMENT = 500;

    /** The stored parts of the rule, then the entries it matched; buildParameters() binds them in this order. */
    private const string MATCH_CONDITION = '(rule.id = ? AND rule.action = ? AND rule.action_target_id = ?'
        . ' AND rule.kind = ? AND rule.normalized_term = ? AND entry.id IN (?))';

    private const array MATCH_TYPES = [
        ParameterType::INTEGER,
        ParameterType::STRING,
        ParameterType::INTEGER,
        ParameterType::STRING,
        ParameterType::STRING,
        ArrayParameterType::INTEGER,
    ];

    private function __construct(private string $table, private string $select, private string $condition)
    {
    }

    /**
     * @param string $table the table with its columns, e.g. "muted_entry (user_id, entry_id)"
     * @param string $select their values, from `rule` and `entry`
     */
    public static function into(string $table, string $select, string $condition = '1 = 1'): self
    {
        return new self($table, $select, $condition);
    }

    /**
     * Whether `rule` covers the feed now: a rule on all feeds, or one that chose it.
     *
     * @param string $feedId an SQL expression, e.g. "entry.feed_id"
     */
    public static function buildFeedCondition(string $feedId): string
    {
        return \sprintf(
            '(rule.all_feeds = 1 OR EXISTS (SELECT 1 FROM rule_subscription chosen'
            . ' JOIN subscription ON subscription.id = chosen.subscription_id'
            . ' WHERE chosen.rule_id = rule.id AND subscription.feed_id = %s))',
            $feedId,
        );
    }

    /**
     * @param list<RuleMatchModel> $matches for an entry, each user's lowest rule id first
     *
     * @return int the rows written
     */
    public function store(Connection $connection, array $matches): int
    {
        $written = 0;
        foreach (array_chunk($matches, self::MATCHES_PER_STATEMENT) as $chunk) {
            $written += $this->storeChunk($connection, $chunk);
        }

        return $written;
    }

    /** @param non-empty-list<RuleMatchModel> $matches */
    private function storeChunk(Connection $connection, array $matches): int
    {
        $matchesByRuleId = [];
        foreach ($matches as $match) {
            $matchesByRuleId[$match->rule->id][] = $match;
        }
        $parameters = [array_keys($matchesByRuleId), array_values(array_unique(array_column($matches, 'entryId')))];
        $types = [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER];
        foreach ($matchesByRuleId as $matchesOfRule) {
            array_push($parameters, ...self::buildParameters($matchesOfRule));
            array_push($types, ...self::MATCH_TYPES);
        }

        return (int) $connection->executeStatement(
            $this->buildSql($connection, \count($matchesByRuleId)),
            $parameters,
            $types,
        );
    }

    /**
     * On MySQL the statement locks the rules it reads, and by any index but the primary key it would deadlock with
     * RuleEditor, which locks the row first.
     */
    private function buildSql(Connection $connection, int $ruleCount): string
    {
        return \sprintf(
            'INSERT %s INTO %s SELECT %s FROM rule %s JOIN entry ON rule.id IN (?) AND entry.id IN (?)'
            . ' WHERE (%s) AND %s AND %s ORDER BY entry.id, rule.id',
            DatabasePlatform::insertIgnoreClause($connection),
            $this->table,
            $this->select,
            DatabasePlatform::isMySql($connection) ? 'FORCE INDEX (PRIMARY)' : '',
            implode(' OR ', array_fill(0, $ruleCount, self::MATCH_CONDITION)),
            self::buildFeedCondition('entry.feed_id'),
            $this->condition,
        );
    }

    /**
     * @param non-empty-list<RuleMatchModel> $matches of one rule
     *
     * @return list<int|string|list<int>>
     */
    private static function buildParameters(array $matches): array
    {
        $rule = $matches[0]->rule;

        return [
            $rule->id,
            $rule->action->value,
            $rule->actionTargetId,
            $rule->kind->value,
            $rule->needle,
            array_column($matches, 'entryId'),
        ];
    }
}
