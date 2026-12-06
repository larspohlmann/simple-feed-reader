<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class HardRules
{
    private const LARGE_TABLES = [
        'entry', 'entry_state', 'entry_category', 'subscription_day', 'trending_story_entry',
        'saved_search_entry', 'link_card', 'shared_link', 'canonical_item',
    ];
    private const REQUEST_GUARDED_TABLE = 'entry';
    private const MAX_SORT_INPUT_ROWS = 10_000;

    public function __construct(private AllowList $allowList)
    {
    }

    /** @return list<string> */
    public function violations(ScenarioKind $kind, string $origin, StatementPlan $plan): array
    {
        $violations = [];
        foreach ($plan->tables as $tablePlan) {
            if ($tablePlan->accessType === 'ALL' && in_array($tablePlan->table, self::LARGE_TABLES, true)) {
                $violations['full-scan'][] = 'full scan of ' . $tablePlan->table;
            }
        }
        if ($kind === ScenarioKind::Request && $plan->readsTable(self::REQUEST_GUARDED_TABLE)) {
            $this->noteRequestViolations($plan, $violations);
        }

        return $this->withoutAllowed($origin, $violations);
    }

    /** @param array<string, list<string>> $violations */
    private function noteRequestViolations(StatementPlan $plan, array &$violations): void
    {
        if ($plan->usingFilesort && $this->isTooLarge($plan->largestFilesortInputRows)) {
            $violations['filesort'][] = $this->describeSort('filesort', $plan->largestFilesortInputRows);
        }
        if ($plan->usingTemporaryTable && $this->isTooLarge($plan->largestTemporaryTableInputRows)) {
            $violations['temporary-table'][] = $this->describeSort(
                'temporary table',
                $plan->largestTemporaryTableInputRows,
            );
        }
    }

    private function isTooLarge(int $inputRows): bool
    {
        return $inputRows === StatementPlan::UNKNOWN_INPUT_ROWS || $inputRows > self::MAX_SORT_INPUT_ROWS;
    }

    private function describeSort(string $operation, int $inputRows): string
    {
        $size = $inputRows === StatementPlan::UNKNOWN_INPUT_ROWS
            ? 'an unknown number of'
            : '~' . number_format($inputRows);

        return $operation . ' over ' . $size . ' rows on a request reading ' . self::REQUEST_GUARDED_TABLE;
    }

    /**
     * @param array<string, list<string>> $violations rule => messages
     * @return list<string>
     */
    private function withoutAllowed(string $origin, array $violations): array
    {
        $messages = [];
        foreach ($violations as $rule => $ruleMessages) {
            if (!$this->allowList->isAllowed($origin, $rule)) {
                array_push($messages, ...$ruleMessages);
            }
        }

        return $messages;
    }
}
