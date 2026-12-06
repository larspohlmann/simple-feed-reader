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
            if (
                !str_starts_with($tablePlan->table, self::VIRTUAL_TABLE_PREFIX)
                && !in_array($tablePlan->table, $this->tableNames, true)
            ) {
                $unknown[] = $tablePlan->table;
            }
        }

        return $unknown;
    }
}
