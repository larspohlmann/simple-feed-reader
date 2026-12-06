<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class PlanReader
{
    private const TABLE_NODES = ['table', 'union_result'];
    private const SORTING_OPERATIONS = ['ordering_operation', 'grouping_operation', 'duplicates_removal'];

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
        $inputRows = $this->readInputRows($node);
        if (($node['using_filesort'] ?? false) === true) {
            $walk->usingFilesort = true;
            $walk->largestFilesortInputRows = max($walk->largestFilesortInputRows, $inputRows);
        }
        if (($node['using_temporary_table'] ?? false) === true) {
            $walk->usingTemporaryTable = true;
            $walk->largestTemporaryTableInputRows = max($walk->largestTemporaryTableInputRows, $inputRows);
        }
    }

    /** @param array<mixed> $operation the rows it wraps are the join output of its last table */
    private function readInputRows(array $operation): int
    {
        $joined = $operation['nested_loop'] ?? null;
        if (is_array($joined) && $joined !== []) {
            $lastJoined = end($joined);

            return is_array($lastJoined) ? $this->readRowsProduced($lastJoined['table'] ?? null) : 0;
        }
        if (isset($operation['table'])) {
            return $this->readRowsProduced($operation['table']);
        }
        foreach (self::SORTING_OPERATIONS as $wrapped) {
            if (is_array($operation[$wrapped] ?? null)) {
                return $this->readInputRows($operation[$wrapped]);
            }
        }

        return 0;
    }

    private function readRowsProduced(mixed $table): int
    {
        $rows = is_array($table) ? $table['rows_produced_per_join'] ?? null : null;

        return is_numeric($rows) ? (int) $rows : 0;
    }
}
