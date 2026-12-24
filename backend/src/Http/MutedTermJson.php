<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\Rule;

/**
 * @phpstan-type MutedTermRow array{
 *     id: int, kind: string, term: string, mutedCount: int, backfilling: bool,
 *     allFeeds: bool, subscriptionIds: list<int>
 * }
 */
final class MutedTermJson
{
    /** @return MutedTermRow */
    public static function one(Rule $rule, int $mutedCount): array
    {
        return [
            'id' => $rule->requireId(),
            'kind' => $rule->getKind()->value,
            'term' => $rule->getTerm(),
            'mutedCount' => $mutedCount,
            'backfilling' => $rule->isBackfilling(),
            'allFeeds' => $rule->isForAllFeeds(),
            'subscriptionIds' => self::collectSubscriptionIds($rule),
        ];
    }

    /**
     * @param list<Rule> $rules
     * @param array<int, int> $mutedCounts
     *
     * @return array{terms: list<MutedTermRow>}
     */
    public static function list(array $rules, array $mutedCounts): array
    {
        return [
            'terms' => array_map(
                static fn (Rule $rule): array => self::one($rule, $mutedCounts[$rule->requireId()] ?? 0),
                $rules,
            ),
        ];
    }

    /** @return list<int> */
    private static function collectSubscriptionIds(Rule $rule): array
    {
        $subscriptionIds = $rule->getSubscriptionIds();
        sort($subscriptionIds);

        return $subscriptionIds;
    }
}
