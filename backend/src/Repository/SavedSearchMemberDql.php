<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SavedSearchEntry;

/**
 * The one DQL definition of "one of :user's saved searches holds this entry". The caller binds :user; aliases
 * carry the entry alias, so the fragment can sit once per entry alias in one query.
 */
final class SavedSearchMemberDql
{
    private function __construct()
    {
    }

    public static function buildHeld(string $entryAlias): string
    {
        return self::buildHeldWhere($entryAlias, '');
    }

    /** Only the searches in :searchIds, which the caller binds beside :user. */
    public static function buildHeldInSearches(string $entryAlias): string
    {
        return self::buildHeldWhere($entryAlias, ' AND %3$s.id IN (:searchIds)');
    }

    private static function buildHeldWhere(string $entryAlias, string $searchCondition): string
    {
        return \sprintf(
            'EXISTS (SELECT 1 FROM %1$s %2$s JOIN %2$s.savedSearch %3$s'
            . ' WHERE %2$s.entry = %4$s AND %3$s.user = :user' . $searchCondition . ')',
            SavedSearchEntry::class,
            'heldMember' . ucfirst($entryAlias),
            'heldSearch' . ucfirst($entryAlias),
            $entryAlias,
        );
    }
}
