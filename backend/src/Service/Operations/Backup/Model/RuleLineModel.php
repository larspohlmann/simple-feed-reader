<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Model;

use App\Enum\RuleAction;
use App\Service\Library\Rule\Model\RuleConditionModel;

final readonly class RuleLineModel
{
    /**
     * @param list<string>|null $feedUrls null for a rule on all feeds, empty for one with no feed left
     * @param string|null $labelName null for an action without a label
     */
    public function __construct(
        public RuleConditionModel $condition,
        public ?array $feedUrls,
        public RuleAction $action,
        public ?string $labelName = null,
    ) {
    }
}
