<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Enum\EntryView;
use App\Enum\FeedGroup;
use App\Pagination\EntryCursor;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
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
        $this->assertSecondPage(EntryView::All);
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
        $this->assertSecondPage(EntryView::Liked);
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
        $this->assertSecondPage(EntryView::Labeled);
    }

    public function testListOneLabel(): void
    {
        $labelId = $this->seededIds()->findBusiestLabelId($this->mainUserId());

        $this->assertList(
            new EntryQuery($this->mainUserId(), EntryView::Labeled)->withLabelScope(LabelScope::forLabel($labelId)),
            new PlanPin('DateOrderedPage::plainResult', 'entry', 'PRIMARY'),
        );
    }

    public function testListUnreadLabeled(): void
    {
        $this->assertList(
            new EntryQuery($this->mainUserId(), EntryView::Labeled)->withUnreadOnly(),
            new PlanPin('DateOrderedPage::plainResult', 'entry', 'PRIMARY'),
        );
    }

    public function testListUnreadOfOneLabel(): void
    {
        $scope = LabelScope::forLabel($this->seededIds()->findBusiestLabelId($this->mainUserId()));

        $this->assertList(
            new EntryQuery($this->mainUserId(), EntryView::Labeled)->withLabelScope($scope)->withUnreadOnly(),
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

    private function assertSecondPage(EntryView $view): void
    {
        $firstPage = new EntryQuery($this->mainUserId(), $view);
        $lastRow = array_last($this->entries()->listForUser($firstPage));
        self::assertInstanceOf(EntryListRow::class, $lastRow);
        $cursor = new EntryCursor(
            $firstPage->ordering()->sort->requireInstant($lastRow),
            $lastRow->entry->requireId(),
        );

        $this->assertList(new EntryQuery($this->mainUserId(), $view, cursor: $cursor));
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
