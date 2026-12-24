<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Model;

use App\Service\Library\Rule\Model\RuleConditionModel;

final readonly class MutedTermLineModel
{
    /** @param list<string>|null $feedUrls null for a rule on all feeds, empty for one with no feed left */
    public function __construct(
        public RuleConditionModel $definition,
        public ?array $feedUrls,
    ) {
    }
}
