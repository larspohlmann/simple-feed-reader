<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Model;

final readonly class RuleMatchModel
{
    public function __construct(
        public RuleModel $rule,
        public int $entryId,
    ) {
    }
}
