<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\MutedTerm;

final class MutedTermJson
{
    /**
     * @return array{id: int|null, kind: string, term: string, mutedCount: int, backfilling: bool}
     */
    public static function one(MutedTerm $term, int $mutedCount): array
    {
        return [
            'id' => $term->getId(),
            'kind' => $term->getKind()->value,
            'term' => $term->getTerm(),
            'mutedCount' => $mutedCount,
            'backfilling' => $term->isBackfilling(),
        ];
    }

    /**
     * @param list<MutedTerm> $terms
     * @param array<int, int> $mutedCounts
     *
     * @return array{terms: list<array{id: int|null, kind: string, term: string, mutedCount: int, backfilling: bool}>}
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
}
