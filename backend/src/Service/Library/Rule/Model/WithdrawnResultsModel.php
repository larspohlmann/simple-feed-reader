<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Model;

use App\Enum\RuleAction;

/** The entries a rule's action took its result from, with what the rule did to them until then. */
final readonly class WithdrawnResultsModel
{
    /** @param list<int> $entryIds */
    public function __construct(
        public int $ruleId,
        public RuleAction $action,
        public ?int $labelId,
        public array $entryIds,
    ) {
    }

    /** Whether the rule can have a new result on these entries: any other than these two stored its own before. */
    public function allowsTakeoverBy(RuleModel $rule): bool
    {
        return $rule->id === $this->ruleId
            || ($rule->action === $this->action && $rule->labelId === $this->labelId);
    }
}
