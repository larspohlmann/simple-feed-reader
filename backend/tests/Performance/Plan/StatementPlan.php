<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class StatementPlan
{
    /** @param list<TablePlan> $tables */
    public function __construct(
        public array $tables,
        public bool $usingFilesort,
        public bool $usingTemporaryTable,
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
