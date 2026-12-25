<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Entity\Label;
use App\Enum\FeedGroup;
use App\Repository\NetworkScope;
use App\Repository\TrendingStoryListQuery;
use App\Service\Library\Reading\ForYouMarkReadService;
use App\Service\Library\Reading\LabelMarkReadService;
use App\Service\Library\Reading\MarkEntriesReadService;
use App\Service\Library\Reading\MarkReadService;
use App\Service\Library\Reading\Model\ReadScopeModel;
use App\Service\Library\Reading\SavedSearchMarkReadService;
use App\Service\Library\Reading\SearchMarkReadService;
use App\Service\Library\Reading\TrendingStoryMarkReadService;
use App\Service\Library\Reading\YourStreamMarkReadService;
use App\Tests\Performance\Plan\PlanPin;
use App\Tests\Performance\Plan\ScenarioKind;
use App\Tests\Performance\Seed\SeedMarker;
use Doctrine\ORM\EntityManagerInterface;

final class MarkReadScenarioTest extends PerfTestCase
{
    private const int MARKED_ENTRY_COUNT = 50;

    private const string UNREAD_MEMBERS_UP_TO = 'SavedSearchEntryRepository::unreadMemberIdsUpTo';

    public function testMarkAllItemsRead(): void
    {
        $this->assertMarkScope(ReadScopeModel::all());
    }

    public function testMarkFeedRead(): void
    {
        $subscriptionId = $this->seededIds()->findBusiestSubscriptionId($this->mainUser()->requireId());

        $this->assertMarkScope(ReadScopeModel::feed($subscriptionId));
    }

    public function testMarkTagRead(): void
    {
        $tagId = $this->seededIds()->findParentTagId($this->mainUser()->requireId());

        $this->assertMarkScope(ReadScopeModel::tag($tagId));
    }

    public function testMarkNetworkRead(): void
    {
        $network = $this->seededIds()->findBusiestNetwork($this->mainUser()->requireId());

        $this->assertMarkScope(ReadScopeModel::network(NetworkScope::whole($network)));
    }

    public function testMarkFeedGroupRead(): void
    {
        $this->assertMarkScope(ReadScopeModel::group(FeedGroup::Feeds));
    }

    public function testMarkFiftyEntriesRead(): void
    {
        $service = $this->service(MarkEntriesReadService::class);
        $user = $this->mainUser();
        $entryIds = $this->seededIds()->findUnreadEntryIds($user->requireId(), self::MARKED_ENTRY_COUNT);

        $this->assertScenario(ScenarioKind::Request, fn () => $service->mark($user, $entryIds));
    }

    public function testMarkForYouRead(): void
    {
        $service = $this->service(ForYouMarkReadService::class);
        $user = $this->mainUser();

        $this->assertScenario(ScenarioKind::Request, fn () => $service->mark($user, $this->now()));
    }

    public function testMarkYourStreamRead(): void
    {
        $service = $this->service(YourStreamMarkReadService::class);
        $user = $this->mainUser();

        $this->assertScenario(
            ScenarioKind::Request,
            fn () => $service->mark($user, $this->now()),
            new PlanPin('YourStreamEntryRepository::findUnreadMemberIdsUpTo', 'entry', 'PRIMARY'),
        );
    }

    public function testMarkSavedSearchesRead(): void
    {
        $service = $this->service(SavedSearchMarkReadService::class);
        $user = $this->mainUser();

        $this->assertScenario(
            ScenarioKind::Request,
            fn () => $service->mark($user, $this->now()),
            new PlanPin(self::UNREAD_MEMBERS_UP_TO, 'saved_search_entry', 'IDX_92B2413F50DC2954'),
            new PlanPin(self::UNREAD_MEMBERS_UP_TO, 'entry', 'PRIMARY'),
        );
    }

    public function testMarkOneSavedSearchRead(): void
    {
        $service = $this->service(SavedSearchMarkReadService::class);
        $user = $this->mainUser();
        $savedSearchId = $this->seededIds()->findSavedSearchIds($user->requireId())[0];

        $this->assertScenario(
            ScenarioKind::Request,
            fn () => $service->markOne($user, $savedSearchId, $this->now()),
            new PlanPin(self::UNREAD_MEMBERS_UP_TO, 'saved_search_entry', 'IDX_92B2413F50DC2954'),
            new PlanPin(self::UNREAD_MEMBERS_UP_TO, 'entry', 'PRIMARY'),
        );
    }

    public function testMarkLabelsRead(): void
    {
        $service = $this->service(LabelMarkReadService::class);
        $user = $this->mainUser();

        $this->assertScenario(
            ScenarioKind::Request,
            fn () => $service->mark($user, $this->now()),
            new PlanPin('EntryProjection::scalarIds', 'entry', 'PRIMARY'),
        );
    }

    public function testMarkOneLabelRead(): void
    {
        $service = $this->service(LabelMarkReadService::class);
        $user = $this->mainUser();
        $label = $this->entityManager->find(Label::class, $this->seededIds()->findBusiestLabelId($user->requireId()));
        self::assertInstanceOf(Label::class, $label);

        $this->assertScenario(
            ScenarioKind::Request,
            fn () => $service->markOne($user, $label, $this->now()),
            new PlanPin('EntryProjection::scalarIds', 'entry', 'PRIMARY'),
        );
    }

    public function testMarkSearchRead(): void
    {
        $service = $this->service(SearchMarkReadService::class);
        $user = $this->mainUser();
        $title = $this->seededIds()->findSubscribedEntryTitle($user->requireId());

        $this->assertScenario(
            ScenarioKind::Request,
            fn () => $service->mark($user, '"' . $title . '"', $this->now()),
        );
    }

    public function testMarkTrendingStoryRead(): void
    {
        $service = $this->service(TrendingStoryMarkReadService::class);
        $userId = $this->mainUser()->requireId();
        $story = new TrendingStoryListQuery($userId, $this->seededIds()->findFirstTrendingStoryId($userId));

        $this->assertScenario(ScenarioKind::Request, fn () => $service->mark($story, $this->now()));
    }

    public function testMarkReadLeavesTheDatasetAsSeeded(): void
    {
        $connection = $this->service(EntityManagerInterface::class)->getConnection();

        self::assertSame(
            SeedMarker::readSeededHiddenStates($connection),
            $this->seededIds()->countHiddenStates($this->mainUser()->requireId()),
        );
    }

    private function assertMarkScope(ReadScopeModel $scope): void
    {
        $service = $this->service(MarkReadService::class);
        $user = $this->mainUser();

        $this->assertScenario(ScenarioKind::Request, fn () => $service->mark($user, $scope, $this->now()));
    }
}
