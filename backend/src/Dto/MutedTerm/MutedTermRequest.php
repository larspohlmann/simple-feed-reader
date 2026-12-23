<?php

declare(strict_types=1);

namespace App\Dto\MutedTerm;

use App\Entity\MutedTerm;
use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use App\Service\Library\Mute\Model\MutedTermFeedsModel;
use App\Service\Library\Subscription\SubscriptionService;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class MutedTermRequest
{
    /** @param list<int> $subscriptionIds */
    public function __construct(
        #[Assert\Choice(callback: 'kinds')]
        public string $kind = '',
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: MutedTerm::TERM_MAX_LENGTH, normalizer: 'trim')]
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
        return array_map(static fn (MutedTermKind $kind): string => $kind->value, MutedTermKind::cases());
    }

    public function toDefinition(): MutedTermDefinitionModel
    {
        return new MutedTermDefinitionModel(MutedTermKind::from($this->kind), $this->term);
    }

    public function toFeeds(): MutedTermFeedsModel
    {
        return new MutedTermFeedsModel($this->allFeeds, $this->subscriptionIds);
    }
}
