<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

/**
 * An index decision a scenario holds on to: every statement from the origin reads the table first with the key.
 * Only the first read counts: later reads of the same table are the subqueries and joins around the driving one.
 */
final readonly class PlanPin
{
    public function __construct(
        public string $origin,
        public string $table,
        public string $key,
    ) {
    }

    /**
     * @param array<string, list<StatementPlan>> $plansByOrigin
     * @return list<string>
     */
    public function collectViolations(array $plansByOrigin): array
    {
        $expectation = $this->origin . ' — ' . $this->table . ': expected key ' . $this->key;
        $plans = $plansByOrigin[$this->origin] ?? [];
        if ($plans === []) {
            return [$expectation . ', but the origin emitted no statement'];
        }
        $keys = array_filter(array_map($this->findFirstReadKey(...), $plans), is_string(...));
        if ($keys === []) {
            return [$expectation . ', but no statement from the origin reads ' . $this->table];
        }
        $otherKeys = array_unique(array_diff($keys, [$this->key]));

        return array_values(array_map(static fn (string $key): string => $expectation . ', got ' . $key, $otherKeys));
    }

    /** @return string|null null when the plan does not read the table, "none" for a read without a key */
    private function findFirstReadKey(StatementPlan $plan): ?string
    {
        foreach ($plan->tables as $tablePlan) {
            if ($tablePlan->table === $this->table) {
                return $tablePlan->key ?? 'none';
            }
        }

        return null;
    }
}
