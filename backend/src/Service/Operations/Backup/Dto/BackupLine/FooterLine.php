<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Service\Operations\Backup\Support\BackupSchema;

/**
 * The backup file's closing line: a count per line kind, so the reader can
 * detect a truncated file rather than silently loading a partial account.
 */
final readonly class FooterLine implements BackupLineInterface
{
    private const array NO_COUNTS = [
        BackupSchema::KIND_TAG => 0,
        BackupSchema::KIND_LABEL => 0,
        BackupSchema::KIND_SAVED_SEARCH => 0,
        BackupSchema::KIND_FEED => 0,
        BackupSchema::KIND_SUBSCRIPTION => 0,
        BackupSchema::KIND_ENTRY => 0,
        BackupSchema::KIND_ENTRY_STATE => 0,
        BackupSchema::KIND_ENTRY_SHARE => 0,
    ];

    /**
     * @param array<string, int> $counts kind => count over each counted line kind
     */
    public function __construct(
        public array $counts,
    ) {
    }

    /** @param array<string, int> $counts an absent kind counts zero */
    public static function fromCounts(array $counts): self
    {
        return new self(counts: array_replace(self::NO_COUNTS, $counts));
    }
}
