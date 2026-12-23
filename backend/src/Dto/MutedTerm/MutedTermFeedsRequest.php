<?php

declare(strict_types=1);

namespace App\Dto\MutedTerm;

use App\Service\Library\Mute\Model\MutedTermFeedsModel;
use App\Service\Library\Subscription\SubscriptionService;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class MutedTermFeedsRequest
{
    /** @param list<int> $subscriptionIds */
    public function __construct(
        public bool $allFeeds,
        #[Assert\Count(max: SubscriptionService::MAX_BULK_REQUEST_IDS)]
        #[Assert\All([new Assert\Type('integer'), new Assert\Positive()])]
        public array $subscriptionIds = [],
    ) {
    }

    public function toFeeds(): MutedTermFeedsModel
    {
        return new MutedTermFeedsModel($this->allFeeds, $this->subscriptionIds);
    }
}
