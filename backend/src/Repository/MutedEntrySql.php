<?php

declare(strict_types=1);

namespace App\Repository;

use App\Enum\VoteScore;

/**
 * The native-SQL twin of MutedEntryDql, for Trending's DBAL reads: a muted_entry row of the reader in `$userColumn`,
 * or a YouTube Short while their preference hides those, unless they starred, kept, liked, shared or labelled the
 * entry by hand. Keep the conditions in step with MutedEntryDql.
 */
final class MutedEntrySql
{
    private function __construct()
    {
    }

    public static function buildNotMuted(string $entryAlias, string $userColumn): string
    {
        return \sprintf(
            '((NOT EXISTS (SELECT 1 FROM muted_entry %1$s_muted WHERE %1$s_muted.user_id = %2$s'
            . ' AND %1$s_muted.entry_id = %1$s.id) AND NOT %3$s) OR %4$s)',
            $entryAlias,
            $userColumn,
            self::buildUnwantedShortCondition($entryAlias, $userColumn),
            self::buildExemptCondition($entryAlias, $userColumn),
        );
    }

    private static function buildUnwantedShortCondition(string $entryAlias, string $userColumn): string
    {
        return \sprintf(
            '(%1$s.is_short = 1 AND EXISTS (SELECT 1 FROM user_reading_settings %1$s_settings'
            . ' WHERE %1$s_settings.user_id = %2$s AND %1$s_settings.hide_shorts = 1))',
            $entryAlias,
            $userColumn,
        );
    }

    private static function buildExemptCondition(string $entryAlias, string $userColumn): string
    {
        return \sprintf(
            '(EXISTS (SELECT 1 FROM entry_state %1$s_state WHERE %1$s_state.entry_id = %1$s.id'
            . ' AND %1$s_state.user_id = %2$s AND (%1$s_state.favorited_at IS NOT NULL'
            . ' OR %1$s_state.kept_at IS NOT NULL OR %1$s_state.liked_at IS NOT NULL))'
            . ' OR EXISTS (SELECT 1 FROM social_like %1$s_like'
            . ' WHERE %1$s_like.canonical_item_id = %1$s.canonical_item_id AND %1$s_like.user_id = %2$s)'
            . ' OR EXISTS (SELECT 1 FROM discussion_vote %1$s_upvote'
            . ' WHERE %1$s_upvote.canonical_item_id = %1$s.canonical_item_id'
            . ' AND %1$s_upvote.user_id = %2$s AND %1$s_upvote.score = %3$d)'
            . ' OR EXISTS (SELECT 1 FROM entry_share %1$s_share WHERE %1$s_share.entry_id = %1$s.id'
            . ' AND %1$s_share.user_id = %2$s)'
            . ' OR EXISTS (SELECT 1 FROM entry_label %1$s_label JOIN label %1$s_label_owner'
            . ' ON %1$s_label_owner.id = %1$s_label.label_id AND %1$s_label_owner.user_id = %2$s'
            . ' WHERE %1$s_label.entry_id = %1$s.id AND %1$s_label.by_hand = 1))',
            $entryAlias,
            $userColumn,
            VoteScore::Up->value,
        );
    }
}
