<?php

declare(strict_types=1);

namespace App\Doctrine;

/**
 * SQLite indexes only the favourited and kept states: with NULLs in them, ANALYZE rates the indexes selective for
 * unmarked states. DBAL cannot map the partial shape, so a SQLite migration that rebuilds entry_state runs
 * installPartial() again.
 */
final readonly class EntryStateMarkIndexes
{
    /** @var array<string, string> index name => the mark's date column */
    public const array COLUMNS = [
        'idx_entry_state_user_favorited_at' => 'favorited_at',
        'idx_entry_state_user_kept_at' => 'kept_at',
    ];

    /** @return list<string> */
    public static function installPartial(): array
    {
        $statements = [];
        foreach (self::COLUMNS as $index => $column) {
            $statements[] = 'DROP INDEX IF EXISTS ' . $index;
            $statements[] = \sprintf(
                'CREATE INDEX %1$s ON entry_state (user_id, %2$s) WHERE %2$s IS NOT NULL',
                $index,
                $column,
            );
        }

        return $statements;
    }
}
