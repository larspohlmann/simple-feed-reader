<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final class PlanWalk
{
    private const RANGE_CHECKED = 'range_checked';

    /** @var list<TablePlan> */
    public array $tables = [];
    public bool $usingFilesort = false;
    public bool $usingTemporaryTable = false;
    public int $largestFilesortInputRows = 0;
    public int $largestTemporaryTableInputRows = 0;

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
        $rows = $node['rows_examined_per_scan'] ?? 0;
        $accessType = $this->readAccessType($node);
        $this->tables[] = new TablePlan(
            $this->tableAliases[$name] ?? $name,
            $accessType,
            is_string($key) ? $key : null,
            $this->readKeyParts($node['used_key_parts'] ?? []),
            is_numeric($rows) ? (int) $rows : 0,
            isset($node['materialized_from_subquery']),
        );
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
