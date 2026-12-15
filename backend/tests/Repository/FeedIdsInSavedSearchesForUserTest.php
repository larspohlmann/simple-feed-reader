<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\InclusionChange;
use App\Entity\SavedSearchNetworkInclusion;
use App\Enum\SocialNetwork;
use App\Repository\FeedRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\RequiresServices;
use App\Tests\Support\SeedsUsers;

final class FeedIdsInSavedSearchesForUserTest extends DbTestCase
{
    use RequiresServices;
    use SeedsUsers;

    public function testOnlyTheReadersOwnIncludedFeedsAreAnswered(): void
    {
        $reader = $this->user('feeds-in-saved-searches@example.com');
        $other = $this->user('other-reader@example.com');
        $feeds = new NetworkFeedSubscriptions($this->entityManager);
        $plain = $feeds->subscribe($reader, NetworkFeedSubscriptions::PLAIN);
        $included = $feeds->subscribe($reader, NetworkFeedSubscriptions::MASTODON_PROFILE);
        $feeds->subscribe($reader, NetworkFeedSubscriptions::BLUESKY_PROFILE);
        $feeds->subscribe($reader, 'https://off.example.com/feed.xml')
            ->changeInclusions(new InclusionChange(savedSearches: false));
        $feeds->subscribe($other, 'https://other.example.com/feed.xml');
        $this->entityManager->persist(new SavedSearchNetworkInclusion($reader, SocialNetwork::Mastodon));
        $this->entityManager->persist(new SavedSearchNetworkInclusion($other, SocialNetwork::Bluesky));
        $this->entityManager->flush();

        self::assertEqualsCanonicalizing(
            [$plain->getFeed()->requireId(), $included->getFeed()->requireId()],
            $this->requireFromContainer(FeedRepository::class)->idsInSavedSearchesForUser($reader->requireId()),
        );
    }
}
