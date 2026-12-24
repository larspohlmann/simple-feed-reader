<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Model;

use App\Entity\Rule;
use App\Enum\RuleAction;
use App\Exception\InvalidSelectionException;

final readonly class RuleDefinitionModel
{
    /** @throws InvalidSelectionException when Label has no label, or another action has one */
    public function __construct(
        public RuleConditionModel $condition,
        public RuleAction $action,
        public ?int $labelId = null,
    ) {
        if (RuleAction::Label === $action && null === $labelId) {
            throw new InvalidSelectionException('labelId must name a label when the action is label.');
        }
        if (RuleAction::Label !== $action && null !== $labelId) {
            throw new InvalidSelectionException('labelId must be empty unless the action is label.');
        }
    }

    public static function fromRule(Rule $rule): self
    {
        return new self(
            new RuleConditionModel($rule->getKind(), $rule->getTerm()),
            $rule->getAction(),
            $rule->getLabel()?->requireId(),
        );
    }

    public function isSameAs(self $other): bool
    {
        return $this->action === $other->action
            && $this->labelId === $other->labelId
            && $this->condition->kind === $other->condition->kind
            && $this->condition->term === $other->condition->term;
    }
}
