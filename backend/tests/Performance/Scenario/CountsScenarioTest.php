<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Repository\RecommendationItemRepository;
use App\Repository\SocialNotificationRepository;
use App\Service\Curation\Trending\TrendingStories;
use App\Service\Curation\Trending\TrendingStoryFollowing;
use App\Service\Curation\YourStream\YourStreamTallyReader;
use App\Service\Library\Subscription\SubscriptionTallyReader;
use App\Tests\Performance\Plan\PlanPin;
use App\Tests\Performance\Plan\ScenarioKind;

final class CountsScenarioTest extends PerfTestCase
{
    public function testCountsPoll(): void
    {
        $tallies = $this->service(SubscriptionTallyReader::class);
        $user = $this->mainUser();

        $this->assertScenario(
            ScenarioKind::Request,
            static fn () => $tallies->countTallies($user),
            new PlanPin('UnreadCountRepository::perSubscription', 'entry', 'idx_entry_feed_root'),
            new PlanPin('SubscriptionEntryCountRepository::forUser', 'entry', 'idx_entry_feed_root'),
        );
    }

    public function testForYouBadgePoll(): void
    {
        $items = $this->service(RecommendationItemRepository::class);
        $userId = $this->mainUser()->requireId();

        $this->assertScenario(
            ScenarioKind::Request,
            static fn () => $items->countForYou($userId),
        );
    }

    public function testYourStreamBadgePoll(): void
    {
        $stream = $this->service(YourStreamTallyReader::class);
        $userId = $this->mainUser()->requireId();

        $this->assertScenario(
            ScenarioKind::Request,
            static fn () => $stream->readTally($userId),
        );
    }

    public function testNotificationsBadgePoll(): void
    {
        $notifications = $this->service(SocialNotificationRepository::class);
        $user = $this->mainUser();

        $this->assertScenario(
            ScenarioKind::Request,
            static fn () => $notifications->countUnseenGroups($user),
        );
    }

    public function testTrendingBadgePoll(): void
    {
        $stories = $this->service(TrendingStories::class);
        $user = $this->mainUser();

        $this->assertScenario(
            ScenarioKind::Request,
            static fn () => $stories->countDayStories($user),
        );
    }

    public function testFollowedStoriesPoll(): void
    {
        $following = $this->service(TrendingStoryFollowing::class);
        $userId = $this->mainUser()->requireId();
        foreach ($this->seededIds()->findBusiestStoryIds($userId, 10) as $storyId) {
            $following->follow($userId, $storyId);
        }

        $this->assertScenario(
            ScenarioKind::Request,
            static fn () => $following->followedBy($userId),
            new PlanPin('TrendingStoryEntryListRepository::findUnreadMembersByStory', 'entry', 'PRIMARY'),
        );
    }
}
