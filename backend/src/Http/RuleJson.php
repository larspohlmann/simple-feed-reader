<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\Rule;

/**
 * @phpstan-type RuleRow array{
 *     id: int, kind: string, term: string, allFeeds: bool, subscriptionIds: list<int>,
 *     action: array{type: string, labelId?: int}, matchCount: int, matching: bool
 * }
 */
final class RuleJson
{
    /**
     * @param array<int, int> $matchCounts by rule id, without a rule that has no result
     *
     * @return RuleRow
     */
    public static function one(Rule $rule, array $matchCounts): array
    {
        return [
            'id' => $rule->requireId(),
            'kind' => $rule->getKind()->value,
            'term' => $rule->getTerm(),
            'allFeeds' => $rule->isForAllFeeds(),
            'subscriptionIds' => self::collectSubscriptionIds($rule),
            'action' => self::buildAction($rule),
            'matchCount' => $matchCounts[$rule->requireId()] ?? 0,
            'matching' => $rule->isBackfilling(),
        ];
    }

    /**
     * @param list<Rule> $rules
     * @param array<int, int> $matchCounts by rule id, without a rule that has no result
     *
     * @return array{rules: list<RuleRow>}
     */
    public static function list(array $rules, array $matchCounts): array
    {
        return [
            'rules' => array_map(static fn (Rule $rule): array => self::one($rule, $matchCounts), $rules),
        ];
    }

    /** @return array{type: string, labelId?: int} */
    private static function buildAction(Rule $rule): array
    {
        $type = ['type' => $rule->getAction()->value];
        $label = $rule->getLabel();

        return null === $label ? $type : $type + ['labelId' => $label->requireId()];
    }

    /** @return list<int> */
    private static function collectSubscriptionIds(Rule $rule): array
    {
        $subscriptionIds = $rule->getSubscriptionIds();
        sort($subscriptionIds);

        return $subscriptionIds;
    }
}
