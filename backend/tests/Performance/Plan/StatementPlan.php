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

    public function identity(): string
    {
        $tables = array_map(static fn (TablePlan $table): string => $table->identity(), $this->tables);

        return implode(' | ', $tables)
            . ($this->usingFilesort ? ' | filesort' : '')
            . ($this->usingTemporaryTable ? ' | temporary' : '');
    }

    /** Both plans share an identity, so their tables pair up by position. */
    #[\NoDiscard]
    public function withLargerRows(self $other): self
    {
        $tables = [];
        foreach ($this->tables as $index => $table) {
            $tables[] = $table->withRowsExaminedPerScan(
                max($table->rowsExaminedPerScan, $other->tables[$index]->rowsExaminedPerScan),
            );
        }

        return clone($this, ['tables' => $tables]);
    }
}
