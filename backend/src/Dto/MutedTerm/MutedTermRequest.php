<?php

declare(strict_types=1);

namespace App\Dto\MutedTerm;

use App\Entity\Rule;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\Model\RuleFeedsModel;
use App\Service\Library\Subscription\SubscriptionService;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class MutedTermRequest
{
    /** @param list<int> $subscriptionIds */
    public function __construct(
        #[Assert\Choice(callback: 'kinds')]
        public string $kind = '',
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: Rule::TERM_MAX_LENGTH, normalizer: 'trim')]
        public string $term = '',
        public bool $allFeeds = true,
        #[Assert\Count(max: SubscriptionService::MAX_BULK_REQUEST_IDS)]
        #[Assert\All([new Assert\Type('integer'), new Assert\Positive()])]
        public array $subscriptionIds = [],
    ) {
    }

    /** @return list<string> */
    public static function kinds(): array
    {
        return array_map(static fn (RuleConditionKind $kind): string => $kind->value, RuleConditionKind::cases());
    }

    public function toDefinition(): RuleDefinitionModel
    {
        return new RuleDefinitionModel(
            new RuleConditionModel(RuleConditionKind::from($this->kind), $this->term),
            RuleAction::Mute,
        );
    }

    public function toFeeds(): RuleFeedsModel
    {
        return new RuleFeedsModel($this->allFeeds, $this->subscriptionIds);
    }
}
