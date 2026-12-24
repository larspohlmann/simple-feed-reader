<?php

declare(strict_types=1);

namespace App\Dto\Rule;

use App\Entity\Rule;
use App\Enum\RuleConditionKind;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\Model\RuleFeedsModel;
use App\Service\Library\Subscription\SubscriptionService;
use Symfony\Component\Validator\Constraints as Assert;

/** A whole rule. $allFeeds has no default: a change that leaves it out must not widen a rule on chosen feeds. */
final readonly class RuleRequest
{
    /** @param list<int> $subscriptionIds */
    public function __construct(
        public RuleConditionKind $kind,
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: Rule::TERM_MAX_LENGTH, normalizer: 'trim')]
        public string $term,
        public bool $allFeeds,
        #[Assert\Valid]
        public RuleActionRequest $action,
        #[Assert\Count(max: SubscriptionService::MAX_BULK_REQUEST_IDS)]
        #[Assert\All([new Assert\Type('integer'), new Assert\Positive()])]
        public array $subscriptionIds = [],
    ) {
    }

    public function toDefinition(): RuleDefinitionModel
    {
        return new RuleDefinitionModel(
            new RuleConditionModel($this->kind, $this->term),
            $this->action->type,
            $this->action->labelId,
        );
    }

    public function toFeeds(): RuleFeedsModel
    {
        return new RuleFeedsModel($this->allFeeds, $this->subscriptionIds);
    }
}
