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
            array_push($messages, ...$this->comparePlans($scenario, $key, $expected[$key]->plan, $entry->plan));
        }
        foreach (array_keys($expected) as $key) {
            if (!isset($actual[$key])) {
                $messages[] = $scenario . ': stale baseline statement ' . $key;
            }
        }

        return $messages;
    }

    /** @return list<string> */
    private function comparePlans(string $scenario, string $key, StatementPlan $expected, StatementPlan $actual): array
    {
        $prefix = $scenario . ': ' . $this->originOf($key) . ' — ';
        $messages = [];
        if (count($expected->tables) !== count($actual->tables)) {
            $messages[] = $prefix . 'tables ' . $this->tableNames($expected) . ' → ' . $this->tableNames($actual);
        }
        foreach ($actual->tables as $index => $table) {
            if (isset($expected->tables[$index])) {
                array_push($messages, ...$this->compareTables($prefix, $expected->tables[$index], $table));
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
        if ($expected->table !== $actual->table) {
            return [$prefix . 'table ' . $expected->table . ' → ' . $actual->table];
        }

        $messages = [];
        if ($expected->key !== $actual->key) {
            $messages[] = $prefix . 'key ' . ($expected->key ?? 'none') . ' → ' . ($actual->key ?? 'none');
        }
        if ($expected->accessType !== $actual->accessType) {
            $messages[] = $prefix . 'access ' . $expected->accessType . ' → ' . $actual->accessType;
        }
        if ($actual->rowsExaminedPerScan > $expected->rowsExaminedPerScan * self::ROW_GROWTH_LIMIT) {
            $messages[] = $prefix . 'rows ' . $this->formatRows($expected->rowsExaminedPerScan)
                . ' → ' . $this->formatRows($actual->rowsExaminedPerScan);
        }

        return $messages;
    }

    private function originOf(string $key): string
    {
        return (string) preg_replace('/ [0-9a-f]{10}$/', '', $key);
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
