<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Model;

use App\Enum\RuleAction;

final readonly class RuleDefinitionModel
{
    public function __construct(
        public RuleConditionModel $condition,
        public RuleAction $action,
    ) {
    }
}
