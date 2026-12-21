<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EntryLabel;
use App\Entity\EntryState;
use App\Entity\MutedEntry;
use Doctrine\ORM\QueryBuilder;

/**
 * The one DQL definition of "a muted term hides it": a muted_entry row of :user, unless the entry is starred, kept,
 * liked, shared or labelled by :user. The caller binds :user; every alias carries the entry alias, so the fragment
 * sits beside EntryLikeDql and EntryShareDql on the same entry and once per entry alias in one query. Its native
 * twin is MutedEntrySql: change the exemptions in both.
 */
final class MutedEntryDql
{
    private const string EXEMPT_ALIAS_PREFIX = 'exempt';

    private function __construct()
    {
    }

    /** Through the `:user` the caller binds. */
    public static function restrict(QueryBuilder $qb, EntryAliases $aliases): void
    {
        $qb->andWhere(self::buildNotMuted($aliases->entry));
    }

    public static function buildNotMuted(string $entryAlias): string
    {
        return \sprintf(
            '(NOT EXISTS (%s) OR %s)',
            self::buildMutedRowQuery($entryAlias),
            self::buildExemptCondition($entryAlias),
        );
    }

    public static function buildMutedOnly(string $entryAlias): string
    {
        return \sprintf(
            '(EXISTS (%s) AND NOT %s)',
            self::buildMutedRowQuery($entryAlias),
            self::buildExemptCondition($entryAlias),
        );
    }

    /** Through the `:user` and `:mutedTermId` the caller binds: the term countHiddenByTermForUser() counts it under. */
    public static function buildMutedByTerm(string $entryAlias): string
    {
        $termRow = 'mutedTermRow' . ucfirst($entryAlias);

        return \sprintf(
            'EXISTS (SELECT 1 FROM %1$s %2$s WHERE %2$s.user = :user AND %2$s.entry = %3$s'
            . ' AND IDENTITY(%2$s.mutedTerm) = :mutedTermId)',
            MutedEntry::class,
            $termRow,
            $entryAlias,
        );
    }

    private static function buildMutedRowQuery(string $entryAlias): string
    {
        $mutedRow = 'mutedRow' . ucfirst($entryAlias);

        return \sprintf(
            'SELECT 1 FROM %1$s %2$s WHERE %2$s.user = :user AND %2$s.entry = %3$s',
            MutedEntry::class,
            $mutedRow,
            $entryAlias,
        );
    }

    private static function buildExemptCondition(string $entryAlias): string
    {
        $suffix = ucfirst($entryAlias);
        $state = 'exemptState' . $suffix;
        $label = 'exemptLabel' . $suffix;
        $labelOwner = 'exemptLabelOwner' . $suffix;

        return \sprintf(
            '(EXISTS (SELECT 1 FROM %1$s %2$s WHERE %2$s.entry = %3$s AND %2$s.user = :user'
            . ' AND (%2$s.favoritedAt IS NOT NULL OR %2$s.keptAt IS NOT NULL OR %4$s))'
            . ' OR %5$s OR %6$s'
            . ' OR EXISTS (SELECT 1 FROM %7$s %8$s JOIN %8$s.label %9$s WITH %9$s.user = :user'
            . ' WHERE %8$s.entry = %3$s))',
            EntryState::class,
            $state,
            $entryAlias,
            EntryLikeDql::buildLocalLikeCondition($state),
            EntryLikeDql::buildNetworkLikeCondition($entryAlias, self::EXEMPT_ALIAS_PREFIX),
            EntryShareDql::buildSharedCondition($entryAlias, self::EXEMPT_ALIAS_PREFIX),
            EntryLabel::class,
            $label,
            $labelOwner,
        );
    }
}
