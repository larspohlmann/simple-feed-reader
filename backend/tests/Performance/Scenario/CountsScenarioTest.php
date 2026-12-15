<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\TrendingStories;
use App\Service\Curation\Trending\TrendingStoryFollowing;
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

    public function testTrendingBadgePoll(): void
    {
        $stories = $this->service(TrendingStories::class);
        $user = $this->mainUser();

        $this->assertScenario(
            ScenarioKind::Request,
            static fn () => $stories->tallyUnopened($user, TrendingWindow::Day),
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
            new PlanPin('TrendingStoryEntryListRepository::findUnreadMemberIdsByStory', 'entry', 'PRIMARY'),
        );
    }
}
