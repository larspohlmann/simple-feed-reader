<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DiscussionVote;
use App\Entity\EntryLabel;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Entity\MutedEntry;
use App\Entity\SocialLike;

/**
 * The one DQL definition of "a muted term hides it": a muted_entry row of :user, unless the entry is starred, kept,
 * liked, shared or labelled by :user. The caller binds :user; every alias carries the entry alias, so the fragment
 * sits beside EntryLikeDql and EntryShareDql on the same entry and once per entry alias in one query. Its native
 * twin is MutedEntrySql: change the exemptions in both.
 */
final class MutedEntryDql
{
    private function __construct()
    {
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
        $like = 'exemptLike' . $suffix;
        $upvote = 'exemptUpvote' . $suffix;
        $share = 'exemptShare' . $suffix;
        $label = 'exemptLabel' . $suffix;
        $labelOwner = 'exemptLabelOwner' . $suffix;

        return \sprintf(
            '(EXISTS (SELECT 1 FROM %1$s %2$s WHERE %2$s.entry = %3$s AND %2$s.user = :user'
            . ' AND (%2$s.isFavorite = true OR %2$s.isKept = true OR %4$s))'
            . ' OR EXISTS (SELECT 1 FROM %5$s %6$s WHERE %6$s.canonicalItem = %3$s.canonicalItem AND %6$s.user = :user)'
            . ' OR EXISTS (SELECT 1 FROM %7$s %8$s WHERE %8$s.canonicalItem = %3$s.canonicalItem'
            . ' AND %8$s.user = :user AND %9$s)'
            . ' OR EXISTS (SELECT 1 FROM %10$s %11$s WHERE %11$s.entry = %3$s AND %11$s.user = :user)'
            . ' OR EXISTS (SELECT 1 FROM %12$s %13$s JOIN %13$s.label %14$s WITH %14$s.user = :user'
            . ' WHERE %13$s.entry = %3$s))',
            EntryState::class,
            $state,
            $entryAlias,
            EntryLikeDql::buildLocalLikeCondition($state),
            SocialLike::class,
            $like,
            DiscussionVote::class,
            $upvote,
            EntryLikeDql::buildUpvoteCondition($upvote),
            EntryShare::class,
            $share,
            EntryLabel::class,
            $label,
            $labelOwner,
        );
    }
}
