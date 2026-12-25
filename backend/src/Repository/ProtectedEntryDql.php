<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EntryState;
use Doctrine\ORM\QueryBuilder;

/** An entry is protected iff any user favorited or kept it. */
final class ProtectedEntryDql
{
    public static function exclude(QueryBuilder $qb, string $entryAlias): void
    {
        $qb->andWhere(\sprintf(
            'NOT EXISTS (SELECT IDENTITY(protector.user) FROM %s protector WHERE protector.entry = %s AND %s)',
            EntryState::class,
            $entryAlias,
            self::buildMarkedCondition('protector'),
        ));
    }

    public static function buildMarkedCondition(string $stateAlias): string
    {
        return \sprintf('(%1$s.favoritedAt IS NOT NULL OR %1$s.keptAt IS NOT NULL)', $stateAlias);
    }

    private function __construct()
    {
    }
}
