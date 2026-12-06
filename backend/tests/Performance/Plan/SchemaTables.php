<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class SchemaTables
{
    private const VIRTUAL_TABLE_PREFIX = '<';

    /** @param list<string> $tableNames */
    public function __construct(private array $tableNames)
    {
    }

    /**
     * A name left unknown is an alias the plan reader could not map, which would slip past the hard rules.
     *
     * @return list<string>
     */
    public function collectUnknownTables(StatementPlan $plan): array
    {
        $unknown = [];
        foreach ($plan->tables as $tablePlan) {
            if (!$this->isVirtual($tablePlan) && !in_array($tablePlan->table, $this->tableNames, true)) {
                $unknown[] = $tablePlan->table;
            }
        }

        return $unknown;
    }

    /** A derived table or CTE keeps its own alias as its name; only `materialized_from_subquery` marks it. */
    private function isVirtual(TablePlan $tablePlan): bool
    {
        return $tablePlan->isMaterialized || str_starts_with($tablePlan->table, self::VIRTUAL_TABLE_PREFIX);
    }
}
