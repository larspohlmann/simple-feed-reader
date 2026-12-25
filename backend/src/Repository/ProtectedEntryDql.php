<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EntryLabel;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use Doctrine\ORM\QueryBuilder;

/** An entry is protected iff any user favorited, kept or shared it, or labelled it by hand. */
final class ProtectedEntryDql
{
    public static function exclude(QueryBuilder $qb, string $entryAlias): void
    {
        $qb->andWhere(\sprintf(
            'NOT EXISTS (
                SELECT IDENTITY(protector.user) FROM %1$s protector
                WHERE protector.entry = %4$s
                  AND (protector.favoritedAt IS NOT NULL OR protector.keptAt IS NOT NULL)
            ) AND NOT EXISTS (SELECT IDENTITY(share.user) FROM %2$s share WHERE share.entry = %4$s)
              AND NOT EXISTS (
                SELECT IDENTITY(protectingLabel.label) FROM %3$s protectingLabel
                WHERE protectingLabel.entry = %4$s AND protectingLabel.byHand = true
            )',
            EntryState::class,
            EntryShare::class,
            EntryLabel::class,
            $entryAlias,
        ));
    }

    private function __construct()
    {
    }
}
