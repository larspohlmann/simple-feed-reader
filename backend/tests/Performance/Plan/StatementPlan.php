<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class StatementPlan
{
    public const UNKNOWN_INPUT_ROWS = -1;

    /** @param list<TablePlan> $tables */
    public function __construct(
        public array $tables,
        public bool $usingFilesort,
        public bool $usingTemporaryTable,
        public int $largestFilesortInputRows = 0,
        public int $largestTemporaryTableInputRows = 0,
    ) {
    }

    public function readsTable(string $table): bool
    {
        foreach ($this->tables as $tablePlan) {
            if ($tablePlan->table === $table) {
                return true;
            }
        }

        return false;
    }
}
