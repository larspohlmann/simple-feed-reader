<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class PlanReader
{
    private const TABLE_NODES = ['table', 'union_result'];
    private const SORTING_OPERATIONS = ['ordering_operation', 'grouping_operation', 'duplicates_removal'];
    private const WRAPPING_OPERATIONS = [
        'ordering_operation', 'grouping_operation', 'duplicates_removal', 'buffer_result', 'windowing',
    ];

    public function parsePlan(string $explainJson, string $sql): StatementPlan
    {
        $document = json_decode($explainJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($document)) {
            throw new \UnexpectedValueException('EXPLAIN output is not a JSON object.');
        }

        $walk = new PlanWalk(StatementFingerprint::tableAliases($sql));
        $this->walk($document, null, $walk);

        return new StatementPlan(
            $walk->tables,
            $walk->usingFilesort,
            $walk->usingTemporaryTable,
            $walk->largestFilesortInputRows,
            $walk->largestTemporaryTableInputRows,
        );
    }

    /** @param array<mixed> $node */
    private function walk(array $node, ?string $parentKey, PlanWalk $walk): void
    {
        $this->noteSortingFlags($node, $parentKey, $walk);
        if (in_array($parentKey, self::TABLE_NODES, true)) {
            $walk->addTable($node);
        }

        foreach ($node as $key => $child) {
            if (is_array($child)) {
                $this->walk($child, is_string($key) ? $key : $parentKey, $walk);
            }
        }
    }

    /** @param array<mixed> $node */
    private function noteSortingFlags(array $node, ?string $parentKey, PlanWalk $walk): void
    {
        if (!in_array($parentKey, self::SORTING_OPERATIONS, true)) {
            return;
        }
        $inputRows = $this->readInputRows($node) ?? StatementPlan::UNKNOWN_INPUT_ROWS;
        if (($node['using_filesort'] ?? false) === true) {
            $walk->usingFilesort = true;
            $walk->largestFilesortInputRows = $this->largerInput($walk->largestFilesortInputRows, $inputRows);
        }
        if (($node['using_temporary_table'] ?? false) === true) {
            $walk->usingTemporaryTable = true;
            $walk->largestTemporaryTableInputRows = $this->largerInput(
                $walk->largestTemporaryTableInputRows,
                $inputRows,
            );
        }
    }

    private function largerInput(int $known, int $candidate): int
    {
        if ($known === StatementPlan::UNKNOWN_INPUT_ROWS || $candidate === StatementPlan::UNKNOWN_INPUT_ROWS) {
            return StatementPlan::UNKNOWN_INPUT_ROWS;
        }

        return max($known, $candidate);
    }

    /**
     * @param array<mixed> $operation the rows it wraps are the join output of its last table
     * @return int|null null when no estimate can be derived
     */
    private function readInputRows(array $operation): ?int
    {
        $joined = $operation['nested_loop'] ?? null;
        if (is_array($joined) && $joined !== []) {
            $lastJoined = end($joined);

            return is_array($lastJoined) ? $this->readInputRows($lastJoined) : null;
        }
        if (is_array($operation['table'] ?? null)) {
            return $this->readRowsProduced($operation['table']);
        }
        foreach (self::WRAPPING_OPERATIONS as $wrapped) {
            if (is_array($operation[$wrapped] ?? null)) {
                return $this->readInputRows($operation[$wrapped]);
            }
        }

        return null;
    }

    /** @param array<mixed> $table */
    private function readRowsProduced(array $table): ?int
    {
        $rows = $table['rows_produced_per_join'] ?? null;

        return is_numeric($rows) ? (int) $rows : null;
    }
}
