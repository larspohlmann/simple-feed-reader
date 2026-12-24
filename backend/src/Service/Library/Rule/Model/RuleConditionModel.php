<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Model;

use App\Enum\RuleConditionKind;

/** A condition as the user typed it, its term trimmed: what a request or backup line adds and a muted entry names. */
final readonly class RuleConditionModel
{
    public string $term;

    public function __construct(
        public RuleConditionKind $kind,
        string $term,
    ) {
        $this->term = trim($term);
    }
}
