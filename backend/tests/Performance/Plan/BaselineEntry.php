<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class BaselineEntry
{
    public function __construct(
        public string $fingerprint,
        public StatementPlan $plan,
    ) {
    }

    /** @return array{fingerprint: string, plan: array{tables: list<array{table: string, accessType: string, key: string|null, usedKeyParts: list<string>, rowsExaminedPerScan: int}>, usingFilesort: bool, usingTemporaryTable: bool}} */
    public function toArray(): array
    {
        $tables = [];
        foreach ($this->plan->tables as $tablePlan) {
            $tables[] = [
                'table' => $tablePlan->table,
                'accessType' => $tablePlan->accessType,
                'key' => $tablePlan->key,
                'usedKeyParts' => $tablePlan->usedKeyParts,
                'rowsExaminedPerScan' => $tablePlan->rowsExaminedPerScan,
            ];
        }

        return [
            'fingerprint' => $this->fingerprint,
            'plan' => [
                'tables' => $tables,
                'usingFilesort' => $this->plan->usingFilesort,
                'usingTemporaryTable' => $this->plan->usingTemporaryTable,
            ],
        ];
    }

    /** @param array{fingerprint: string, plan: array{tables: list<array{table: string, accessType: string, key: string|null, usedKeyParts: list<string>, rowsExaminedPerScan: int}>, usingFilesort: bool, usingTemporaryTable: bool}} $entry */
    public static function fromArray(array $entry): self
    {
        $tables = [];
        foreach ($entry['plan']['tables'] as $table) {
            $tables[] = new TablePlan(
                $table['table'],
                $table['accessType'],
                $table['key'],
                $table['usedKeyParts'],
                $table['rowsExaminedPerScan'],
            );
        }

        return new self(
            $entry['fingerprint'],
            new StatementPlan($tables, $entry['plan']['usingFilesort'], $entry['plan']['usingTemporaryTable']),
        );
    }
}
