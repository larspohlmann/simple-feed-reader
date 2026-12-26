<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EntryState;
use App\Entity\MutedEntry;
use App\Entity\ReadingSettings;
use Doctrine\ORM\QueryBuilder;

/**
 * The one DQL definition of "the lists leave it out": a muted_entry row of :user, or a YouTube Short while :user's
 * preference hides those, unless the entry is starred, kept, liked, shared or labelled by hand by :user. The caller
 * binds :user; every alias carries the entry alias, so the fragment sits beside EntryLikeDql, EntryShareDql and
 * EntryLabelDql on the same entry and once per entry alias in one query. buildMutedOnly() and buildMutedByRule() ask
 * about rules alone. Its native twin is MutedEntrySql: change the conditions in both.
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
            '(NOT %s OR %s)',
            self::buildUnwanted($entryAlias),
            self::buildExemptCondition($entryAlias),
        );
    }

    /** A rule mutes it, or it is a Short and :user hides those; whether an exemption brings it back is not asked. */
    public static function buildUnwanted(string $entryAlias): string
    {
        return \sprintf(
            '(EXISTS (%s) OR %s)',
            self::buildMutedRowQuery($entryAlias),
            self::buildUnwantedShortCondition($entryAlias),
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

    /** Through the `:user` and `:mutedRuleId` the caller binds: the rule countHiddenByRuleForUser() counts it under. */
    public static function buildMutedByRule(string $entryAlias): string
    {
        $ruleRow = 'mutedRuleRow' . ucfirst($entryAlias);

        return \sprintf(
            'EXISTS (SELECT 1 FROM %1$s %2$s WHERE %2$s.user = :user AND %2$s.entry = %3$s'
            . ' AND IDENTITY(%2$s.rule) = :mutedRuleId)',
            MutedEntry::class,
            $ruleRow,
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

    private static function buildUnwantedShortCondition(string $entryAlias): string
    {
        $settings = 'shortsSettings' . ucfirst($entryAlias);

        return \sprintf(
            '(%3$s.location.isShort = true AND EXISTS (SELECT 1 FROM %1$s %2$s'
            . ' WHERE %2$s.user = :user AND %2$s.hidingShorts = true))',
            ReadingSettings::class,
            $settings,
            $entryAlias,
        );
    }

    private static function buildExemptCondition(string $entryAlias): string
    {
        $state = 'exemptState' . ucfirst($entryAlias);

        return \sprintf(
            '(EXISTS (SELECT 1 FROM %1$s %2$s WHERE %2$s.entry = %3$s AND %2$s.user = :user'
            . ' AND (%2$s.favoritedAt IS NOT NULL OR %2$s.keptAt IS NOT NULL OR %4$s))'
            . ' OR %5$s OR %6$s OR %7$s)',
            EntryState::class,
            $state,
            $entryAlias,
            EntryLikeDql::buildLocalLikeCondition($state),
            EntryLikeDql::buildNetworkLikeCondition($entryAlias, self::EXEMPT_ALIAS_PREFIX),
            EntryShareDql::buildSharedCondition($entryAlias, self::EXEMPT_ALIAS_PREFIX),
            EntryLabelDql::buildHandLabeledCondition($entryAlias, self::EXEMPT_ALIAS_PREFIX),
        );
    }
}
