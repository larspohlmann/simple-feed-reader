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
        if ($plan->usingFilesort) {
            $violations['filesort'][] = 'filesort on a request reading ' . self::REQUEST_GUARDED_TABLE;
        }
        if ($plan->usingTemporaryTable) {
            $violations['temporary-table'][] = 'temporary table on a request reading ' . self::REQUEST_GUARDED_TABLE;
        }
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
