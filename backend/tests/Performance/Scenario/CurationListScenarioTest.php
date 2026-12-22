<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Enum\TrendingWindow;
use App\Repository\EntryListPage;
use App\Repository\ForYouFeedQuery;
use App\Repository\SavedSearchListQuery;
use App\Repository\SavedSearchRepository;
use App\Repository\TrendingStoryListQuery;
use App\Repository\YourStreamEntryRepository;
use App\Service\Curation\Recommendation\Feed\ForYouFeed;
use App\Service\Curation\Trending\TrendingStories;
use App\Service\Curation\Trending\TrendingStoryEntries;
use App\Service\Library\Search\SavedSearchEntries;
use App\Service\Library\Search\SavedSearchTallies;
use App\Tests\Performance\Plan\PlanPin;
use App\Tests\Performance\Plan\ScenarioKind;

final class CurationListScenarioTest extends PerfTestCase
{
    private const string MEMBER_COUNTS = 'SavedSearchEntryRepository::memberCountsBySavedSearch';

    private const string UNREAD_MEMBER_IDS = 'SavedSearchEntryRepository::unreadMemberIdsBySavedSearch';

    private const string LIST_MEMBERS = 'SavedSearchEntryRepository::listMembers';

    public function testForYouPage(): void
    {
        $feed = $this->service(ForYouFeed::class);
        $query = new ForYouFeedQuery($this->mainUser());

        $this->assertScenario(ScenarioKind::Request, fn () => $feed->page($query));
    }

    public function testYourStreamMembers(): void
    {
        $members = $this->service(YourStreamEntryRepository::class);
        $userId = $this->mainUser()->requireId();

        $this->assertScenario(
            ScenarioKind::Request,
            fn () => $members->listMembers($userId, new EntryListPage()),
            new PlanPin('YourStreamEntryRepository::listMembers', 'entry', 'PRIMARY'),
        );
    }

    public function testSavedSearchTallies(): void
    {
        $tallies = $this->service(SavedSearchTallies::class);
        $userId = $this->mainUser()->requireId();
        $savedSearches = $this->service(SavedSearchRepository::class)->findForUser($userId);

        $this->assertScenario(
            ScenarioKind::Request,
            fn () => $tallies->forAll($savedSearches, $userId),
            new PlanPin(self::MEMBER_COUNTS, 'saved_search_entry', 'IDX_92B2413F50DC2954'),
            new PlanPin(self::MEMBER_COUNTS, 'entry', 'PRIMARY'),
            new PlanPin(self::UNREAD_MEMBER_IDS, 'saved_search_entry', 'IDX_92B2413F50DC2954'),
            new PlanPin(self::UNREAD_MEMBER_IDS, 'entry', 'PRIMARY'),
        );
    }

    public function testSavedSearchEntriesAll(): void
    {
        $entries = $this->service(SavedSearchEntries::class);
        $userId = $this->mainUser()->requireId();
        $query = new SavedSearchListQuery($userId, $this->seededIds()->findSavedSearchIds($userId));

        $this->assertScenario(
            ScenarioKind::Request,
            fn () => $entries->list($query),
            new PlanPin(self::LIST_MEMBERS, 'saved_search_entry', 'IDX_92B2413F50DC2954'),
            new PlanPin(self::LIST_MEMBERS, 'entry', 'PRIMARY'),
        );
    }

    public function testSavedSearchEntriesOne(): void
    {
        $entries = $this->service(SavedSearchEntries::class);
        $userId = $this->mainUser()->requireId();
        $query = new SavedSearchListQuery($userId, [$this->seededIds()->findSavedSearchIds($userId)[0]]);

        $this->assertScenario(
            ScenarioKind::Request,
            fn () => $entries->list($query),
            new PlanPin(self::LIST_MEMBERS, 'saved_search_entry', 'IDX_92B2413F50DC2954'),
            new PlanPin(self::LIST_MEMBERS, 'entry', 'PRIMARY'),
        );
    }

    public function testTrendingStories(): void
    {
        $stories = $this->service(TrendingStories::class);
        $userId = $this->mainUser()->requireId();

        $this->assertScenario(ScenarioKind::Request, fn () => $stories->forReader($userId, TrendingWindow::Day));
    }

    public function testTrendingStoryEntries(): void
    {
        $entries = $this->service(TrendingStoryEntries::class);
        $userId = $this->mainUser()->requireId();
        $query = new TrendingStoryListQuery($userId, $this->seededIds()->findFirstTrendingStoryId($userId));

        $this->assertScenario(ScenarioKind::Request, fn () => $entries->list($query));
    }
}
