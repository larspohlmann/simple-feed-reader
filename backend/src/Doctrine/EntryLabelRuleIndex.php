<?php

declare(strict_types=1);

namespace App\Doctrine;

/**
 * SQLite indexes only the labels a rule set: with NULLs in it, ANALYZE can rate the index selective for hand labels.
 * DBAL cannot map the partial shape, so a SQLite migration that rebuilds entry_label runs installPartial() again.
 */
final readonly class EntryLabelRuleIndex
{
    public const string NAME = 'idx_entry_label_rule';

    /** @return list<string> */
    public static function installPartial(): array
    {
        return [
            'DROP INDEX IF EXISTS ' . self::NAME,
            'CREATE INDEX ' . self::NAME . ' ON entry_label (rule_id) WHERE rule_id IS NOT NULL',
        ];
    }
}
