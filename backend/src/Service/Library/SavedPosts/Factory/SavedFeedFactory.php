<?php

declare(strict_types=1);

namespace App\Service\Library\SavedPosts\Factory;

use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Ingestion\Feed\Factory\FeedFactory;
use App\Service\Library\SavedPosts\Support\SavedFeedUrl;

final readonly class SavedFeedFactory
{
    public function __construct(
        private FeedFactory $feedFactory,
        private NaiveUtcClock $clock,
    ) {
    }

    public function feed(int $userId, ?SocialNetwork $network): Feed
    {
        return $this->feedFactory->create(
            SavedFeedUrl::buildUrl($userId, $network),
            SourceFormat::SAVED,
            $network === null ? 'Saved articles' : 'Saved from ' . $network->displayName(),
        );
    }

    public function subscription(User $user, Feed $feed, int $position): Subscription
    {
        $subscription = new Subscription($user, $feed, $this->clock->now());
        $subscription->setPosition($position);
        $subscription->changeInclusions(new InclusionChange(allItems: false, forYou: false, yourStream: false));

        return $subscription;
    }
}
