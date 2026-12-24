<?php

declare(strict_types=1);

namespace App\Dto\Rule;

use App\Enum\RuleAction;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final readonly class RuleActionRequest
{
    public function __construct(
        public RuleAction $type,
        #[Assert\Positive]
        public ?int $labelId = null,
    ) {
    }

    #[Assert\Callback]
    public function validateLabelId(ExecutionContextInterface $context): void
    {
        if ((RuleAction::Label === $this->type) === (null !== $this->labelId)) {
            return;
        }
        $context->buildViolation('Name a label when the type is label, and none otherwise.')
            ->atPath('labelId')
            ->addViolation();
    }
}
