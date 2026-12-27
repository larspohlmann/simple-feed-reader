<?php

declare(strict_types=1);

namespace App\Doctrine;

/** The join-order and index hints EntryPlanHintWalker renders onto an entry query's outer SELECT. */
enum EntryPlanHint
{
    /** Drives the join from `entry`, for the chronological fan-in list (#1040). */
    case DateOrderedWalk;

    /** Also forces idx_entry_url_hash, for the per-page duplicate lookup (#1098). */
    case DuplicateLookup;

    /** Forces idx_entry_article_hash for the share lookup; unhinted, a full page drives from the whole stream (#2698). */
    case ArticleShareLookup;

    /**
     * Forces idx_entry_feed_root: unhinted, one subscription's page intersects feed_id and parent_id, and the
     * retention over-cap tally aggregates on a temporary table, seconds instead of 40 ms (#2823). A rule's progress
     * count takes it too: off the primary key it reads wide rows for over a second (#3291).
     */
    case FeedRootWalk;

    /**
     * Forces idx_entry_fold_keys for a count or an id read that folds copies: unhinted, MySQL takes the primary key and
     * reads a page of wide rows for nearly every entry (#3219).
     */
    case FoldKeyLookup;

    /** Drives the saved-search tallies from the memberships; unhinted, MySQL may walk every subscribed root. */
    case SavedSearchMemberWalk;

    /** Keeps a membership-filtered read off idx_entry_feed_root; with it, MySQL 8.0 walks every subscribed root (#2769). */
    case SavedSearchMembershipFilter;

    /** Drives a Your stream read from its members; unhinted, MySQL may walk every subscribed root (#3165). */
    case StreamMemberWalk;

    /** Reads ids off the primary key; unhinted, MySQL may skip-scan another index and sort all of them (#3291). */
    case IdWalk;

    public const string URL_HASH_INDEX_NAME = 'idx_entry_url_hash';

    public const string ARTICLE_HASH_INDEX_NAME = 'idx_entry_article_hash';

    public const string FEED_ROOT_INDEX_NAME = 'idx_entry_feed_root';

    public const string FOLD_KEYS_INDEX_NAME = 'idx_entry_fold_keys';

    public const string ENTRY_DQL_ALIAS = 'e';

    public const string SAVED_SEARCH_DQL_ALIAS = 'ss';

    public const string MEMBERSHIP_DQL_ALIAS = 'sse';

    public const string STREAM_MEMBER_DQL_ALIAS = 'streamMember';

    /**
     * @param \Closure(string): string $resolveSqlAlias the SQL table alias of a DQL alias in the query being rendered
     */
    public function optimizerHint(\Closure $resolveSqlAlias): string
    {
        $entryAlias = $resolveSqlAlias(self::ENTRY_DQL_ALIAS);
        $joinPrefix = 'JOIN_PREFIX(' . $entryAlias . ')';
        $forceIndex = static fn (string $indexName): string => 'INDEX(' . $entryAlias . ' ' . $indexName . ')';

        return match ($this) {
            self::DateOrderedWalk => $joinPrefix,
            self::DuplicateLookup => $joinPrefix . ' ' . $forceIndex(self::URL_HASH_INDEX_NAME),
            self::ArticleShareLookup => $joinPrefix . ' ' . $forceIndex(self::ARTICLE_HASH_INDEX_NAME),
            self::FeedRootWalk => $forceIndex(self::FEED_ROOT_INDEX_NAME),
            self::FoldKeyLookup => $forceIndex(self::FOLD_KEYS_INDEX_NAME),
            self::IdWalk => $forceIndex('PRIMARY'),
            self::SavedSearchMembershipFilter => 'NO_INDEX(' . $entryAlias . ' ' . self::FEED_ROOT_INDEX_NAME . ')',
            self::StreamMemberWalk => 'JOIN_PREFIX('
                . $resolveSqlAlias(self::STREAM_MEMBER_DQL_ALIAS) . ', ' . $entryAlias . ')',
            self::SavedSearchMemberWalk => 'JOIN_PREFIX('
                . $resolveSqlAlias(self::SAVED_SEARCH_DQL_ALIAS) . ', '
                . $resolveSqlAlias(self::MEMBERSHIP_DQL_ALIAS) . ', '
                . $entryAlias . ')',
        };
    }
}
