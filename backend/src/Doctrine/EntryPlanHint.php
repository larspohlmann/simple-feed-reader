<?php

declare(strict_types=1);

namespace App\Doctrine;

/**
 * The join-order plans EntryPlanHintWalker can render onto an entry query's
 * outer SELECT, keyed to the entry table's own SQL alias.
 */
enum EntryPlanHint
{
    /** Drives the join from `entry`, for the chronological fan-in list (#1040). */
    case DateOrderedWalk;

    /** Also forces idx_entry_url_hash, for the per-page duplicate lookup (#1098). */
    case DuplicateLookup;

    /** Forces idx_entry_article_hash for the share lookup; unhinted, a full page drives from the whole stream (#2698). */
    case ArticleShareLookup;

    public const string URL_HASH_INDEX_NAME = 'idx_entry_url_hash';

    public const string ARTICLE_HASH_INDEX_NAME = 'idx_entry_article_hash';

    public function optimizerHint(string $entryAlias): string
    {
        $joinPrefix = 'JOIN_PREFIX(' . $entryAlias . ')';
        $forceIndex = static fn (string $index): string => $joinPrefix . ' INDEX(' . $entryAlias . ' ' . $index . ')';

        return match ($this) {
            self::DateOrderedWalk => $joinPrefix,
            self::DuplicateLookup => $forceIndex(self::URL_HASH_INDEX_NAME),
            self::ArticleShareLookup => $forceIndex(self::ARTICLE_HASH_INDEX_NAME),
        };
    }
}
