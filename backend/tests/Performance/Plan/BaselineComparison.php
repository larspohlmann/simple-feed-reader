<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class BaselineComparison
{
    private const ROW_GROWTH_LIMIT = 2.0;

    /**
     * @param array<string, BaselineEntry> $expected
     * @param array<string, BaselineEntry> $actual
     * @return list<string>
     */
    public function compare(string $scenario, array $expected, array $actual): array
    {
        $messages = [];
        foreach ($actual as $key => $entry) {
            if (!isset($expected[$key])) {
                $messages[] = $scenario . ': new statement ' . $key;
                continue;
            }
            $prefix = $scenario . ': ' . $entry->origin . ' — ';
            foreach ($entry->variants as $plan) {
                array_push($messages, ...$this->compareWithVariants($prefix, $expected[$key], $plan));
            }
        }
        foreach (array_keys($expected) as $key) {
            if (!isset($actual[$key])) {
                $messages[] = $scenario . ': stale baseline statement ' . $key;
            }
        }

        return $messages;
    }

    /**
     * A recorded variant only bounds the rows; an unseen plan is listed against the variant it differs from least.
     *
     * @return list<string>
     */
    private function compareWithVariants(string $prefix, BaselineEntry $recorded, StatementPlan $actual): array
    {
        $matched = $recorded->findVariant($actual);
        if ($matched !== null) {
            return $this->comparePlans($prefix, $matched, $actual);
        }
        $closest = [];
        foreach ($recorded->variants as $variant) {
            $differences = $this->comparePlans($prefix, $variant, $actual);
            if ($closest === [] || count($differences) < count($closest)) {
                $closest = $differences;
            }
        }
        $header = sprintf(
            '%splan not seen before; differences to the closest of %d recorded variant(s):',
            $prefix,
            count($recorded->variants),
        );

        return [$header, ...$closest];
    }

    /** @return list<string> */
    private function comparePlans(string $prefix, StatementPlan $expected, StatementPlan $actual): array
    {
        $messages = [];
        if ($this->tableNames($expected) !== $this->tableNames($actual)) {
            $messages[] = $prefix . 'tables ' . $this->tableNames($expected) . ' → ' . $this->tableNames($actual);
        }
        $expectedTables = $this->indexByOccurrence($expected);
        foreach ($this->indexByOccurrence($actual) as $occurrence => $table) {
            if (isset($expectedTables[$occurrence])) {
                array_push($messages, ...$this->compareTables($prefix, $expectedTables[$occurrence], $table));
            }
        }
        if ($expected->usingFilesort !== $actual->usingFilesort) {
            $messages[] = $prefix . 'filesort ' . $this->flag($expected->usingFilesort)
                . ' → ' . $this->flag($actual->usingFilesort);
        }
        if ($expected->usingTemporaryTable !== $actual->usingTemporaryTable) {
            $messages[] = $prefix . 'temporary table ' . $this->flag($expected->usingTemporaryTable)
                . ' → ' . $this->flag($actual->usingTemporaryTable);
        }

        return $messages;
    }

    /** @return list<string> */
    private function compareTables(string $prefix, TablePlan $expected, TablePlan $actual): array
    {
        $prefix .= $actual->table . ': ';
        $messages = [];
        if ($expected->key !== $actual->key) {
            $messages[] = $prefix . 'key ' . ($expected->key ?? 'none') . ' → ' . ($actual->key ?? 'none');
        }
        if ($expected->accessType !== $actual->accessType) {
            $messages[] = $prefix . 'access ' . $expected->accessType . ' → ' . $actual->accessType;
        }
        if ($expected->usedKeyParts !== $actual->usedKeyParts) {
            $messages[] = $prefix . 'key parts [' . implode(', ', $expected->usedKeyParts)
                . '] → [' . implode(', ', $actual->usedKeyParts) . ']';
        }
        if ($actual->rowsExaminedPerScan > $expected->rowsExaminedPerScan * self::ROW_GROWTH_LIMIT) {
            $messages[] = $prefix . 'rows ' . $this->formatRows($expected->rowsExaminedPerScan)
                . ' → ' . $this->formatRows($actual->rowsExaminedPerScan);
        }

        return $messages;
    }

    /**
     * A join order change pairs each table with its own baseline plan, the nth read of a table with its nth.
     *
     * @return array<string, TablePlan> "table#n" => plan
     */
    private function indexByOccurrence(StatementPlan $plan): array
    {
        $tables = [];
        $occurrences = [];
        foreach ($plan->tables as $table) {
            $occurrences[$table->table] = ($occurrences[$table->table] ?? 0) + 1;
            $tables[$table->table . '#' . $occurrences[$table->table]] = $table;
        }

        return $tables;
    }

    private function tableNames(StatementPlan $plan): string
    {
        $names = array_map(static fn (TablePlan $table): string => $table->table, $plan->tables);

        return '[' . implode(', ', $names) . ']';
    }

    private function flag(bool $flag): string
    {
        return $flag ? 'yes' : 'no';
    }

    private function formatRows(int $rows): string
    {
        if ($rows < 1000) {
            return (string) $rows;
        }

        return rtrim(rtrim(number_format($rows / 1000, 1), '0'), '.') . 'k';
    }
}
