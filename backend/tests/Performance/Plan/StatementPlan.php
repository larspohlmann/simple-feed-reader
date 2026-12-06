<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class StatementPlan
{
    public const UNKNOWN_INPUT_ROWS = -1;

    /**
     * @param list<TablePlan> $tables
     * @param int|null $filesortInputRows       null when the plan runs no filesort
     * @param int|null $temporaryTableInputRows null when the plan builds no temporary table
     */
    public function __construct(
        public array $tables,
        public ?int $filesortInputRows = null,
        public ?int $temporaryTableInputRows = null,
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
