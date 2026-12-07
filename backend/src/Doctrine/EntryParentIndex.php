<?php

declare(strict_types=1);

namespace App\Doctrine;

/**
 * SQLite indexes only entries that have a parent: with NULLs in it, ANALYZE rates the index selective for thread roots.
 * DBAL cannot map the partial shape, so a SQLite migration that rebuilds entry runs installPartial() again.
 */
final readonly class EntryParentIndex
{
    public const string NAME = 'idx_entry_parent';

    private const string DROP = 'DROP INDEX IF EXISTS ' . self::NAME;
    private const string CREATE = 'CREATE INDEX ' . self::NAME . ' ON entry (parent_id)';

    /** @return list<string> */
    public static function installPartial(): array
    {
        return [self::DROP, self::CREATE . ' WHERE parent_id IS NOT NULL'];
    }

    /** @return list<string> */
    public static function installFull(): array
    {
        return [self::DROP, self::CREATE];
    }
}
