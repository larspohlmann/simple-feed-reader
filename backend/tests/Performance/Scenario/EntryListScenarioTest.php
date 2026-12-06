<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Enum\EntryView;
use App\Enum\FeedGroup;
use App\Enum\SocialNetwork;
use App\Pagination\EntryCursor;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\EntryListSort;
use App\Repository\EntryQuery;
use App\Repository\NetworkScope;
use App\Tests\Performance\Plan\ScenarioKind;

final class EntryListScenarioTest extends PerfTestCase
{
    public function testListAllItems(): void
    {
        $this->assertList(new EntryQuery($this->mainUserId()));
    }

    public function testListAllItemsSecondPage(): void
    {
        $lastRow = array_last($this->entries()->listForUser(new EntryQuery($this->mainUserId())));
        self::assertInstanceOf(EntryListRow::class, $lastRow);
        $cursor = new EntryCursor(
            EntryListSort::forView(EntryView::All)->requireInstant($lastRow),
            $lastRow->entry->requireId(),
        );

        $this->assertList(new EntryQuery($this->mainUserId(), cursor: $cursor));
    }

    public function testListOneBigFeed(): void
    {
        $subscriptionId = $this->seededIds()->findBusiestSubscriptionId($this->mainUserId());

        $this->assertList(new EntryQuery($this->mainUserId(), subscriptionId: $subscriptionId));
    }

    public function testListTopLevelTag(): void
    {
        $tagId = $this->seededIds()->findParentTagId($this->mainUserId());

        $this->assertList(new EntryQuery($this->mainUserId(), tagId: $tagId));
    }

    public function testListFeedGroup(): void
    {
        $this->assertList(new EntryQuery($this->mainUserId(), feedGroup: FeedGroup::Feeds));
    }

    public function testListNetwork(): void
    {
        $this->assertList(
            new EntryQuery($this->mainUserId(), networkScope: NetworkScope::whole(SocialNetwork::Bluesky)),
        );
    }

    public function testListUnread(): void
    {
        $this->assertList(new EntryQuery($this->mainUserId(), EntryView::Unread));
    }

    public function testListFavorites(): void
    {
        $this->assertList(new EntryQuery($this->mainUserId(), EntryView::Favorites));
    }

    public function testListKept(): void
    {
        $this->assertList(new EntryQuery($this->mainUserId(), EntryView::Kept));
    }

    public function testListViewed(): void
    {
        $this->assertList(new EntryQuery($this->mainUserId(), EntryView::Viewed));
    }

    public function testListLiked(): void
    {
        $this->assertList(new EntryQuery($this->mainUserId(), EntryView::Liked));
    }

    public function testListMuted(): void
    {
        $query = new EntryQuery($this->mainUserId())->requireMutedListing();

        $statements = $this->captureStatements(fn () => $this->entries()->listMutedForUser($query));

        self::assertNotSame([], $statements);
        $this->assertPlans($this->scenarioName(), ScenarioKind::Request, $statements);
    }

    public function testCountLiked(): void
    {
        $userId = $this->mainUserId();

        $statements = $this->captureStatements(fn () => $this->entries()->countLikedForUser($userId));

        self::assertNotSame([], $statements);
        $this->assertPlans($this->scenarioName(), ScenarioKind::Request, $statements);
    }

    private function assertList(EntryQuery $query): void
    {
        $statements = $this->captureStatements(fn () => $this->entries()->listForUser($query));

        self::assertNotSame([], $statements);
        $this->assertPlans($this->scenarioName(), ScenarioKind::Request, $statements);
    }

    private function mainUserId(): int
    {
        return $this->mainUser()->requireId();
    }

    private function entries(): EntryListRepository
    {
        $entries = self::getContainer()->get(EntryListRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $entries);

        return $entries;
    }
}
