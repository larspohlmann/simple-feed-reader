<?php

declare(strict_types=1);

namespace App\Doctrine;

/** Partial SQLite indexes DBAL cannot map: a migration that rebuilds entry_state reinstalls them. */
final readonly class EntryStateMarkIndexes
{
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
