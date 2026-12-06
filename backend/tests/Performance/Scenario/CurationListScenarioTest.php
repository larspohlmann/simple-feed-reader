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
use App\Tests\Performance\Plan\ScenarioKind;

final class CurationListScenarioTest extends PerfTestCase
{
    public function testForYouPage(): void
    {
        $feed = $this->service(ForYouFeed::class);
        $query = new ForYouFeedQuery($this->mainUser());

        $this->assertScenario(fn () => $feed->page($query));
    }

    public function testYourStreamMembers(): void
    {
        $members = $this->service(YourStreamEntryRepository::class);
        $userId = $this->mainUser()->requireId();

        $this->assertScenario(fn () => $members->listMembers($userId, new EntryListPage()));
    }

    public function testSavedSearchTallies(): void
    {
        $tallies = $this->service(SavedSearchTallies::class);
        $userId = $this->mainUser()->requireId();
        $savedSearches = $this->service(SavedSearchRepository::class)->findForUser($userId);

        $this->assertScenario(fn () => $tallies->forAll($savedSearches, $userId));
    }

    public function testSavedSearchEntriesAll(): void
    {
        $entries = $this->service(SavedSearchEntries::class);
        $userId = $this->mainUser()->requireId();
        $query = new SavedSearchListQuery($userId, $this->seededIds()->findSavedSearchIds($userId));

        $this->assertScenario(fn () => $entries->list($query));
    }

    public function testSavedSearchEntriesOne(): void
    {
        $entries = $this->service(SavedSearchEntries::class);
        $userId = $this->mainUser()->requireId();
        $query = new SavedSearchListQuery($userId, [$this->seededIds()->findSavedSearchIds($userId)[0]]);

        $this->assertScenario(fn () => $entries->list($query));
    }

    public function testTrendingStories(): void
    {
        $stories = $this->service(TrendingStories::class);
        $userId = $this->mainUser()->requireId();

        $this->assertScenario(fn () => $stories->forReader($userId, TrendingWindow::Day));
    }

    public function testTrendingStoryEntries(): void
    {
        $entries = $this->service(TrendingStoryEntries::class);
        $userId = $this->mainUser()->requireId();
        $query = new TrendingStoryListQuery($userId, $this->seededIds()->findFirstTrendingStoryId($userId));

        $this->assertScenario(fn () => $entries->list($query));
    }

    private function assertScenario(callable $scenario): void
    {
        $statements = $this->captureStatements($scenario);

        self::assertNotSame([], $statements);
        $this->assertPlans($this->scenarioName(), ScenarioKind::Request, $statements);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
