<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class PlanReader
{
    private const TABLE_NODES = ['table', 'union_result'];
    private const SORTING_OPERATIONS = ['ordering_operation', 'grouping_operation', 'duplicates_removal'];

    /** @param array<string, string> $tableAliases alias => table, from StatementFingerprint::tableAliases() */
    public function parsePlan(string $explainJson, array $tableAliases = []): StatementPlan
    {
        $document = json_decode($explainJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($document)) {
            throw new \UnexpectedValueException('EXPLAIN output is not a JSON object.');
        }

        $walk = new PlanWalk($tableAliases);
        $this->walk($document, null, $walk);

        return new StatementPlan($walk->tables, $walk->usingFilesort, $walk->usingTemporaryTable);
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
        $walk->usingFilesort = $walk->usingFilesort || ($node['using_filesort'] ?? false) === true;
        $walk->usingTemporaryTable = $walk->usingTemporaryTable || ($node['using_temporary_table'] ?? false) === true;
    }
}
