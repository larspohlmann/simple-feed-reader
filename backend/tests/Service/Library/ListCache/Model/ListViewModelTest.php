<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache\Model;

use App\Enum\EntryView;
use App\Enum\FeedGroup;
use App\Enum\ListOrder;
use App\Enum\SocialNetwork;
use App\Pagination\EntryCursor;
use App\Repository\EntryQuery;
use App\Repository\LabelScope;
use App\Repository\NetworkScope;
use App\Service\Library\ListCache\Model\ListViewModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListViewModelTest extends TestCase
{
    /**
     * @return iterable<string, array{EntryQuery}>
     */
    public static function everyScope(): iterable
    {
        $first = static fn (EntryView $view = EntryView::All): EntryQuery => new EntryQuery(
            5,
            $view,
            limit: EntryQuery::MAX_LIMIT,
        );

        yield 'unread' => [$first(EntryView::Unread)];
        yield 'all' => [$first()];
        yield 'subscription' => [new EntryQuery(5, EntryView::All, subscriptionId: 7, limit: 100)];
        yield 'tag' => [new EntryQuery(5, EntryView::Unread, tagId: 3, limit: 100)];
        yield 'group' => [new EntryQuery(5, EntryView::All, feedGroup: FeedGroup::Tags, limit: 100)];
        yield 'network' => [new EntryQuery(
            5,
            EntryView::All,
            networkScope: NetworkScope::profiles(SocialNetwork::Bluesky),
            limit: 100,
        )];
        yield 'whole network' => [new EntryQuery(
            5,
            EntryView::All,
            networkScope: NetworkScope::whole(SocialNetwork::Lemmy),
            limit: 100,
        )];
    }

    #[DataProvider('everyScope')]
    public function testRoundTripsEveryScope(EntryQuery $query): void
    {
        $view = ListViewModel::fromQuery($query);
        self::assertNotNull($view);

        $restored = ListViewModel::fromKey($view->toKey());
        self::assertEquals($view, $restored);

        $rebuilt = $restored->toQuery(5, ListOrder::OldestFirst);
        self::assertSame($query->view, $rebuilt->view);
        self::assertSame($query->subscriptionId, $rebuilt->subscriptionId);
        self::assertSame($query->tagId, $rebuilt->tagId);
        self::assertEquals($query->networkScope, $rebuilt->networkScope);
        self::assertSame($query->feedGroup, $rebuilt->feedGroup);
        self::assertSame(ListOrder::OldestFirst, $rebuilt->order);
        self::assertSame(5, $rebuilt->userId);
        self::assertSame(100, $rebuilt->limit);
        self::assertNull($rebuilt->cursor);
    }

    #[DataProvider('everyScope')]
    public function testRoundTripsThroughThePageKey(EntryQuery $query): void
    {
        $view = ListViewModel::fromQuery($query);
        self::assertNotNull($view);

        $pageKey = $view->formatPageKey(ListOrder::OldestFirst);

        self::assertSame($view->toKey() . '|asc', $pageKey);
        self::assertEquals($view, ListViewModel::fromPageKey($pageKey));
    }

    public function testRefusesUncacheableQueries(): void
    {
        $base = new EntryQuery(5, EntryView::All, limit: 100);

        self::assertNotNull(ListViewModel::fromQuery($base));
        self::assertNull(ListViewModel::fromQuery(
            new EntryQuery(5, EntryView::All, cursor: new EntryCursor(new \DateTimeImmutable(), 1), limit: 100),
        ));
        self::assertNull(ListViewModel::fromQuery(new EntryQuery(5, EntryView::All, limit: 50)));
        self::assertNull(ListViewModel::fromQuery(new EntryQuery(5, EntryView::Favorites, limit: 100)));
        self::assertNull(ListViewModel::fromQuery($base->withLabelScope(LabelScope::unlabeled())));
        self::assertNull(ListViewModel::fromQuery($base->withMutedOnly()));
    }

    public function testKeysDifferPerScope(): void
    {
        $subscription = ListViewModel::fromQuery(new EntryQuery(5, subscriptionId: 7, limit: 100));
        $tag = ListViewModel::fromQuery(new EntryQuery(5, tagId: 7, limit: 100));

        self::assertNotNull($subscription);
        self::assertNotNull($tag);
        self::assertNotSame($subscription->toKey(), $tag->toKey());
    }

    public function testOnlyTheUnreadViewIsTheUnreadView(): void
    {
        $unread = ListViewModel::fromQuery(new EntryQuery(5, EntryView::Unread, limit: 100));
        $all = ListViewModel::fromQuery(new EntryQuery(5, EntryView::All, limit: 100));

        self::assertTrue($unread?->isUnreadView());
        self::assertFalse($all?->isUnreadView());
    }

    #[DataProvider('malformedKeys')]
    public function testRefusesAMalformedKey(string $key): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ListViewModel::fromKey($key);
    }

    #[DataProvider('malformedKeys')]
    public function testTriesAMalformedKeyAsNull(string $key): void
    {
        self::assertNull(ListViewModel::tryFromKey($key));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'unknown view' => ['v=nope;s=;t=;g=;n='];
        yield 'missing field' => ['v=all;s=;t=;g='];
        yield 'non-numeric id' => ['v=all;s=x;t=;g=;n='];
        yield 'unknown group' => ['v=all;s=;t=;g=zzz;n='];
        yield 'unknown network' => ['v=all;s=;t=;g=;n=gopher'];
        yield 'unknown feed kind' => ['v=all;s=;t=;g=;n=bluesky:zzz'];
    }

    public function testRefusesAPageKeyWithoutAValidOrder(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ListViewModel::fromPageKey('v=all;s=;t=;g=;n=');
    }
}
