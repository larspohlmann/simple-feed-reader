<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\Rule;

/**
 * @phpstan-type RuleRow array{
 *     id: int, kind: string, term: string, allFeeds: bool, subscriptionIds: list<int>,
 *     action: array{type: string, labelId?: int}, matchCount: int, matching: bool, includeInDigest: bool
 * }
 */
final class RuleJson
{
    /** @return RuleRow */
    public static function one(Rule $rule, int $matchCount): array
    {
        return [
            'id' => $rule->requireId(),
            'kind' => $rule->getKind()->value,
            'term' => $rule->getTerm(),
            'allFeeds' => $rule->isForAllFeeds(),
            'subscriptionIds' => self::collectSubscriptionIds($rule),
            'action' => self::buildAction($rule),
            'matchCount' => $matchCount,
            'matching' => $rule->isBackfilling(),
            'includeInDigest' => $rule->isIncludeInDigest(),
        ];
    }

    /**
     * @param list<Rule> $rules
     * @param array<int, int> $matchCounts by rule id; a rule without a result may be missing
     *
     * @return array{rules: list<RuleRow>}
     */
    public static function list(array $rules, array $matchCounts): array
    {
        return [
            'rules' => array_map(
                static fn (Rule $rule): array => self::one($rule, $matchCounts[$rule->requireId()] ?? 0),
                $rules,
            ),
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
