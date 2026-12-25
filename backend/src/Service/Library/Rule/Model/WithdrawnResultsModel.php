<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Model;

use App\Enum\RuleAction;

/** The entries a rule's action took its result from, with what the rule did to them until then. */
final readonly class WithdrawnResultsModel
{
    /**
     * @param list<int> $keptFeedIds the feeds the rule kept its results in; none when it was redefined or removed
     * @param list<int> $entryIds
     */
    public function __construct(
        public int $ruleId,
        public RuleAction $action,
        public int $actionTargetId,
        public array $keptFeedIds,
        public array $entryIds,
        public bool $hasResultPerRule,
    ) {
    }

    /**
     * Whether the rule can have a new result on these entries: the rule itself unless it only dropped feeds, or, where
     * one result serves every rule that does the same, one of those. Any other stored its own before.
     */
    public function allowsTakeoverBy(RuleModel $rule): bool
    {
        if ($rule->id === $this->ruleId) {
            return [] === $this->keptFeedIds;
        }

        return !$this->hasResultPerRule
            && $rule->action === $this->action
            && $rule->actionTargetId === $this->actionTargetId;
    }
}
