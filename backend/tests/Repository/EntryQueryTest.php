<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Enum\EntryView;
use App\Enum\FeedGroup;
use App\Enum\ListOrder;
use App\Enum\SocialNetwork;
use App\Exception\ValidationException;
use App\Pagination\EntryCursor;
use App\Repository\EntryListSort;
use App\Repository\EntryQuery;
use App\Repository\LabelScope;
use App\Repository\NetworkScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntryQueryTest extends TestCase
{
    public function testAllAndUnreadWithNoFeedOrTagHideExcludedFeeds(): void
    {
        self::assertTrue((new EntryQuery(1, EntryView::All))->hidesExcludedFeeds());
        self::assertTrue((new EntryQuery(1, EntryView::Unread))->hidesExcludedFeeds());
    }

    public function testAFeedScopedViewNeverHides(): void
    {
        self::assertFalse((new EntryQuery(1, EntryView::All, subscriptionId: 5))->hidesExcludedFeeds());
        self::assertFalse((new EntryQuery(1, EntryView::Unread, subscriptionId: 5))->hidesExcludedFeeds());
    }

    public function testATagScopedViewNeverHides(): void
    {
        self::assertFalse((new EntryQuery(1, EntryView::All, tagId: 3))->hidesExcludedFeeds());
        self::assertFalse((new EntryQuery(1, EntryView::Unread, tagId: 3))->hidesExcludedFeeds());
    }

    public function testAFeedGroupViewNeverHides(): void
    {
        self::assertFalse((new EntryQuery(1, EntryView::All, feedGroup: FeedGroup::Tags))->hidesExcludedFeeds());
        self::assertFalse((new EntryQuery(1, EntryView::Unread, feedGroup: FeedGroup::Feeds))->hidesExcludedFeeds());
    }

    public function testANetworkScopedViewNeverHides(): void
    {
        $bluesky = new EntryQuery(1, EntryView::All, networkScope: NetworkScope::whole(SocialNetwork::Bluesky));
        $mastodon = new EntryQuery(1, EntryView::Unread, networkScope: NetworkScope::whole(SocialNetwork::Mastodon));

        self::assertFalse($bluesky->hidesExcludedFeeds());
        self::assertFalse($mastodon->hidesExcludedFeeds());
    }

    public function testFavoritesKeptAndViewedNeverHide(): void
    {
        foreach ([EntryView::Favorites, EntryView::Kept, EntryView::Labeled, EntryView::Viewed] as $view) {
            self::assertFalse((new EntryQuery(1, $view))->hidesExcludedFeeds(), $view->value);
        }
    }

    public function testAllAndUnreadFanInAcrossFeeds(): void
    {
        self::assertTrue((new EntryQuery(1, EntryView::All))->isDateOrderedFanIn());
        self::assertTrue((new EntryQuery(1, EntryView::Unread))->isDateOrderedFanIn());
    }

    public function testATagScopedChronologicalViewStillFansIn(): void
    {
        self::assertTrue((new EntryQuery(1, EntryView::All, tagId: 3))->isDateOrderedFanIn());
        self::assertTrue((new EntryQuery(1, EntryView::Unread, tagId: 3))->isDateOrderedFanIn());
    }

    public function testANetworksChronologicalViewSortsByPostTimeAndIsNotDateOrdered(): void
    {
        foreach ([EntryView::All, EntryView::Unread] as $view) {
            $query = new EntryQuery(1, $view, networkScope: NetworkScope::whole(SocialNetwork::Bluesky));

            self::assertSame(EntryListSort::PostedAt, $query->ordering()->sort);
            self::assertFalse($query->isDateOrderedFanIn());
        }
    }

    public function testANetworkFeedsChronologicalViewSortsByPostTimeAndIsNotDateOrdered(): void
    {
        $query = (new EntryQuery(1, EntryView::All, subscriptionId: 5))->withNetworkPosts();

        self::assertSame(EntryListSort::PostedAt, $query->ordering()->sort);
        self::assertFalse($query->isDateOrderedSubscription());
    }

    public function testAnOrdinaryFeedAndASavedViewOfANetworkKeepTheirSort(): void
    {
        $favorites = new EntryQuery(
            1,
            EntryView::Favorites,
            networkScope: NetworkScope::whole(SocialNetwork::Bluesky),
        );

        self::assertSame(
            EntryListSort::PublishedDate,
            (new EntryQuery(1, EntryView::All, subscriptionId: 5))->ordering()->sort,
        );
        self::assertSame(EntryListSort::FavoritedAt, $favorites->ordering()->sort);
    }

    public function testASingleSubscriptionScopeNeverFansIn(): void
    {
        self::assertFalse((new EntryQuery(1, EntryView::All, subscriptionId: 5))->isDateOrderedFanIn());
        self::assertFalse((new EntryQuery(1, EntryView::Unread, subscriptionId: 5))->isDateOrderedFanIn());
    }

    public function testASingleSubscriptionsChronologicalViewIsDateOrdered(): void
    {
        self::assertTrue((new EntryQuery(1, EntryView::All, subscriptionId: 5))->isDateOrderedSubscription());
        self::assertTrue((new EntryQuery(1, EntryView::Unread, subscriptionId: 5))->isDateOrderedSubscription());
    }

    public function testOnlyOneSubscriptionsChronologicalViewIsADateOrderedSubscription(): void
    {
        self::assertFalse((new EntryQuery(1, EntryView::All))->isDateOrderedSubscription());
        self::assertFalse((new EntryQuery(1, EntryView::All, tagId: 3))->isDateOrderedSubscription());
        self::assertFalse((new EntryQuery(1, EntryView::Favorites, subscriptionId: 5))->isDateOrderedSubscription());
        self::assertFalse((new EntryQuery(1, EntryView::Liked, subscriptionId: 5))->isDateOrderedSubscription());
    }

    public function testStateDrivenViewsNeverFanIn(): void
    {
        foreach ([EntryView::Favorites, EntryView::Kept, EntryView::Labeled, EntryView::Viewed] as $view) {
            self::assertFalse((new EntryQuery(1, $view))->isDateOrderedFanIn(), $view->value);
        }
    }

    public function testTheForYouFeedIsNotAnEntryListQuery(): void
    {
        $this->expectException(\LogicException::class);

        new EntryQuery(1, EntryView::ForYou);
    }

    public function testTheOrderingPairsTheViewsSortWithTheRequestedOrder(): void
    {
        $viewed = (new EntryQuery(1, EntryView::Viewed, order: ListOrder::OldestFirst))->ordering();
        self::assertSame(EntryListSort::ViewedAt, $viewed->sort);
        self::assertSame(ListOrder::OldestFirst, $viewed->order);

        $all = (new EntryQuery(1))->ordering();
        self::assertSame(EntryListSort::PublishedDate, $all->sort);
        self::assertSame(ListOrder::NewestFirst, $all->order);
    }

    public function testTheLabeledViewNarrowedToALabelSortsByThatLabel(): void
    {
        $labeled = new EntryQuery(1, EntryView::Labeled);
        $favorites = new EntryQuery(1, EntryView::Favorites);
        $scope = LabelScope::forLabel(12);

        self::assertSame(EntryListSort::LabeledAt, $labeled->ordering()->sort);
        self::assertSame(EntryListSort::ScopedLabelAt, $labeled->withLabelScope($scope)->ordering()->sort);
        self::assertSame(EntryListSort::FavoritedAt, $favorites->withLabelScope($scope)->ordering()->sort);
    }

    public function testTheAllViewKeepsEveryOtherConstructorField(): void
    {
        $unread = new EntryQuery(
            1,
            EntryView::Unread,
            5,
            3,
            new EntryCursor(new \DateTimeImmutable('2026-07-01T00:00:00Z'), 9),
            20,
            ListOrder::OldestFirst,
            NetworkScope::whole(SocialNetwork::Bluesky),
            FeedGroup::Tags,
        );

        $allView = $unread->inAllView();

        self::assertSame(EntryView::All, $allView->view);
        $constructor = new \ReflectionMethod(EntryQuery::class, '__construct');
        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            if ($name === 'view') {
                continue;
            }
            $field = new \ReflectionProperty(EntryQuery::class, $name);
            if ($parameter->isDefaultValueAvailable()) {
                $default = $parameter->getDefaultValue();
                self::assertNotSame($default, $field->getValue($unread), 'the fixture sets ' . $name);
            }
            self::assertSame($field->getValue($unread), $field->getValue($allView), $name);
        }
    }

    public function testALabelScopeIsUnsetUntilAWitherSetsIt(): void
    {
        $favorites = new EntryQuery(userId: 7, view: EntryView::Favorites);

        $labeled = $favorites->withLabelScope(LabelScope::forLabel(12));

        self::assertNull($favorites->labelScope);
        self::assertEquals(LabelScope::forLabel(12), $labeled->labelScope);
        self::assertSame(EntryView::Favorites, $labeled->view);
    }

    public function testTheAllViewKeepsTheLabelScope(): void
    {
        $labeled = new EntryQuery(userId: 7, view: EntryView::Kept)->withLabelScope(LabelScope::unlabeled());

        self::assertEquals(LabelScope::unlabeled(), $labeled->inAllView()->labelScope);
    }

    public function testTheUnreadFilterIsOffUntilAWitherSetsIt(): void
    {
        $labeled = new EntryQuery(1, EntryView::Labeled);

        self::assertFalse($labeled->unreadOnly);
        self::assertTrue($labeled->withUnreadOnly()->unreadOnly);
        self::assertSame(EntryView::Labeled, $labeled->withUnreadOnly()->view);
    }

    public function testWithoutItsReadFilterAListKeepsEverythingElse(): void
    {
        $labeled = new EntryQuery(1, EntryView::Labeled)->withLabelScope(LabelScope::forLabel(12));

        self::assertEquals($labeled, $labeled->withUnreadOnly()->withoutReadFilter());
        self::assertEquals(new EntryQuery(1), new EntryQuery(1, EntryView::Unread)->withoutReadFilter());
    }

    public function testAllItemsListsWhatTheMutesHide(): void
    {
        self::assertTrue((new EntryQuery(1, EntryView::All))->allowsMutedListing());
    }

    /** @return iterable<string, array{EntryQuery}> */
    public static function listsWithNoMutedListing(): iterable
    {
        yield 'unread' => [new EntryQuery(1, EntryView::Unread)];
        yield 'viewed' => [new EntryQuery(1, EntryView::Viewed)];
        yield 'a subscription' => [new EntryQuery(1, EntryView::All, subscriptionId: 5)];
        yield 'a tag' => [new EntryQuery(1, EntryView::All, tagId: 3)];
        yield 'a feed group' => [new EntryQuery(1, EntryView::All, feedGroup: FeedGroup::Feeds)];
        $bluesky = NetworkScope::whole(SocialNetwork::Bluesky);
        yield 'a network' => [new EntryQuery(1, EntryView::All, networkScope: $bluesky)];
        yield 'favorites' => [new EntryQuery(1, EntryView::Favorites)];
    }

    #[DataProvider('listsWithNoMutedListing')]
    public function testEveryOtherListRefusesTheMutedListing(EntryQuery $query): void
    {
        self::assertFalse($query->allowsMutedListing());
        $this->expectException(ValidationException::class);

        $query->requireMutedListing();
    }

    public function testTheMutedListingKeepsTheQuery(): void
    {
        $query = new EntryQuery(1, EntryView::All);

        self::assertSame($query, $query->requireMutedListing());
    }

    public function testARuleIsUnsetUntilAWitherSetsIt(): void
    {
        $query = new EntryQuery(1, EntryView::All);

        self::assertNull($query->mutedRuleId);
        self::assertSame(9, $query->withMutedRule(9)->mutedRuleId);
        self::assertSame(9, $query->withMutedRule(9)->withMutedOnly()->mutedRuleId);
        self::assertNull($query->withMutedRule(9)->withMutedRule(null)->mutedRuleId);
    }
}
