<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Enum\EntryView;
use App\Enum\FeedGroup;
use App\Pagination\EntryCursor;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Repository\EntryListSort;
use App\Repository\EntryQuery;
use App\Repository\LabelScope;
use App\Repository\NetworkScope;
use App\Tests\Performance\Plan\PlanPin;
use App\Tests\Performance\Plan\ScenarioKind;

final class EntryListScenarioTest extends PerfTestCase
{
    public function testListAllItems(): void
    {
        $this->assertList(
            new EntryQuery($this->mainUserId()),
            new PlanPin('DateOrderedPage::hintedResult', 'entry', 'idx_entry_effective'),
        );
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

        $this->assertList(
            new EntryQuery($this->mainUserId(), subscriptionId: $subscriptionId),
            new PlanPin('DateOrderedPage::hintedResult', 'entry', 'idx_entry_feed_root'),
        );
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
        $network = $this->seededIds()->findBusiestNetwork($this->mainUserId());

        $this->assertList(new EntryQuery($this->mainUserId(), networkScope: NetworkScope::whole($network)));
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
        $this->assertList(
            new EntryQuery($this->mainUserId(), EntryView::Liked),
            new PlanPin('DateOrderedPage::plainResult', 'entry', 'PRIMARY'),
        );
    }

    public function testListLikedSecondPage(): void
    {
        $lastRow = array_last($this->entries()->listForUser(new EntryQuery($this->mainUserId(), EntryView::Liked)));
        self::assertInstanceOf(EntryListRow::class, $lastRow);
        $cursor = new EntryCursor(
            EntryListSort::forView(EntryView::Liked)->requireInstant($lastRow),
            $lastRow->entry->requireId(),
        );

        $this->assertList(new EntryQuery($this->mainUserId(), EntryView::Liked, cursor: $cursor));
    }

    public function testListLabeled(): void
    {
        $this->assertList(
            new EntryQuery($this->mainUserId(), EntryView::Labeled),
            new PlanPin('DateOrderedPage::plainResult', 'entry', 'PRIMARY'),
        );
    }

    public function testListLabeledSecondPage(): void
    {
        $firstPage = new EntryQuery($this->mainUserId(), EntryView::Labeled);
        $lastRow = array_last($this->entries()->listForUser($firstPage));
        self::assertInstanceOf(EntryListRow::class, $lastRow);
        $cursor = new EntryCursor(
            EntryListSort::forView(EntryView::Labeled)->requireInstant($lastRow),
            $lastRow->entry->requireId(),
        );

        $this->assertList(new EntryQuery($this->mainUserId(), EntryView::Labeled, cursor: $cursor));
    }

    public function testListOneLabel(): void
    {
        $labelId = $this->seededIds()->findBusiestLabelId($this->mainUserId());

        $this->assertList(
            new EntryQuery($this->mainUserId(), EntryView::Labeled)->withLabelScope(LabelScope::forLabel($labelId)),
            new PlanPin('DateOrderedPage::plainResult', 'entry', 'PRIMARY'),
        );
    }

    public function testListMuted(): void
    {
        $query = new EntryQuery($this->mainUserId())->requireMutedListing();

        $this->assertScenario(ScenarioKind::Request, fn () => $this->entries()->listMutedForUser($query));
    }

    public function testCountLiked(): void
    {
        $userId = $this->mainUserId();

        $this->assertScenario(ScenarioKind::Request, fn () => $this->entries()->countLikedForUser($userId));
    }

    private function assertList(EntryQuery $query, PlanPin ...$pins): void
    {
        $this->assertScenario(ScenarioKind::Request, fn () => $this->entries()->listForUser($query), ...$pins);
    }

    private function mainUserId(): int
    {
        return $this->mainUser()->requireId();
    }

    private function entries(): EntryListRepository
    {
        return $this->service(EntryListRepository::class);
    }
}
