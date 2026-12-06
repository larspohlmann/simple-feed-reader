<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final class PlanWalk
{
    /** @var list<TablePlan> */
    public array $tables = [];
    public bool $usingFilesort = false;
    public bool $usingTemporaryTable = false;

    /** @param array<string, string> $tableAliases */
    public function __construct(private readonly array $tableAliases)
    {
    }

    /** @param array<mixed> $node an EXPLAIN table node */
    public function addTable(array $node): void
    {
        $name = $node['table_name'] ?? null;
        if (!is_string($name)) {
            return;
        }
        $key = $node['key'] ?? null;
        $rows = $node['rows_examined_per_scan'] ?? 0;
        $accessType = $node['access_type'] ?? null;
        $this->tables[] = new TablePlan(
            $this->tableAliases[$name] ?? $name,
            is_string($accessType) ? $accessType : 'unknown',
            is_string($key) ? $key : null,
            $this->readKeyParts($node['used_key_parts'] ?? []),
            is_numeric($rows) ? (int) $rows : 0,
            isset($node['materialized_from_subquery']),
        );
    }

    /** @return list<string> */
    private function readKeyParts(mixed $keyParts): array
    {
        if (!is_array($keyParts)) {
            return [];
        }

        $names = [];
        foreach ($keyParts as $keyPart) {
            if (is_string($keyPart)) {
                $names[] = $keyPart;
            }
        }

        return $names;
    }
}
