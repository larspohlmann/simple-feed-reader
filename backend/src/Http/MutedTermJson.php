<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\MutedTerm;
use App\Entity\Subscription;

/**
 * @phpstan-type MutedTermRow array{
 *     id: int, kind: string, term: string, mutedCount: int, backfilling: bool,
 *     allFeeds: bool, subscriptionIds: list<int>
 * }
 */
final class MutedTermJson
{
    /** @return MutedTermRow */
    public static function one(MutedTerm $term, int $mutedCount): array
    {
        return [
            'id' => $term->requireId(),
            'kind' => $term->getKind()->value,
            'term' => $term->getTerm(),
            'mutedCount' => $mutedCount,
            'backfilling' => $term->isBackfilling(),
            'allFeeds' => $term->isForAllFeeds(),
            'subscriptionIds' => self::collectSubscriptionIds($term),
        ];
    }

    /**
     * @param list<MutedTerm> $terms
     * @param array<int, int> $mutedCounts
     *
     * @return array{terms: list<MutedTermRow>}
     */
    public static function list(array $terms, array $mutedCounts): array
    {
        return [
            'terms' => array_map(
                static fn (MutedTerm $term): array => self::one($term, $mutedCounts[$term->requireId()] ?? 0),
                $terms,
            ),
        ];
    }

    /** @return list<int> */
    private static function collectSubscriptionIds(MutedTerm $term): array
    {
        $subscriptionIds = array_map(
            static fn (Subscription $subscription): int => $subscription->requireId(),
            $term->getSubscriptions(),
        );
        sort($subscriptionIds);

        return $subscriptionIds;
    }
}
