<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final class PlanWalk
{
    private const RANGE_CHECKED = 'range_checked';

    /** @var list<TablePlan> */
    public array $tables = [];
    /** @var array<string, int> the largest input seen under each EXPLAIN sorting flag */
    private array $sortInputRows = [];

    /** @param array<string, string> $tableAliases */
    public function __construct(private readonly array $tableAliases)
    {
    }

    /** @param array<mixed> $node an EXPLAIN table node */
    public function addTable(array $node): void
    {
        $name = $node['table_name'] ?? null;
        if (!is_string($name) || ($node['insert'] ?? false) === true) {
            return;
        }
        $key = $node['key'] ?? null;
        $accessType = $this->readAccessType($node);
        $this->tables[] = new TablePlan(
            $this->tableAliases[$name] ?? $name,
            $accessType,
            is_string($key) ? $key : null,
            isset($node['materialized_from_subquery']),
        );
    }

    public function noteSort(string $flag, int $inputRows): void
    {
        $known = $this->sortInputRows[$flag] ?? null;
        $this->sortInputRows[$flag] = $known === null ? $inputRows : $this->pickLargerInput($known, $inputRows);
    }

    public function findSortInputRows(string $flag): ?int
    {
        return $this->sortInputRows[$flag] ?? null;
    }

    private function pickLargerInput(int $known, int $candidate): int
    {
        if ($known === StatementPlan::UNKNOWN_INPUT_ROWS || $candidate === StatementPlan::UNKNOWN_INPUT_ROWS) {
            return StatementPlan::UNKNOWN_INPUT_ROWS;
        }

        return max($known, $candidate);
    }

    /** @param array<mixed> $node */
    private function readAccessType(array $node): string
    {
        $accessType = $node['access_type'] ?? null;
        if (!is_string($accessType)) {
            return 'unknown';
        }

        return $accessType === 'ALL' && isset($node['range_checked_for_each_record'])
            ? self::RANGE_CHECKED
            : $accessType;
    }
}
