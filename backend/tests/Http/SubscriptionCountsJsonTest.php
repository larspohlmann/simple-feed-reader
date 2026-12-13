<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\SubscriptionCountsJson;
use App\Service\Library\Subscription\Model\SubscriptionTalliesModel;
use App\Service\Library\Subscription\Model\UnreadTotalsModel;
use App\Service\Library\Subscription\Model\YourStreamTallyModel;
use App\Tests\Support\SubscriptionTallies;
use PHPUnit\Framework\TestCase;

final class SubscriptionCountsJsonTest extends TestCase
{
    public function testMapsUnreadAndEntryCountsAndSidebarTotals(): void
    {
        $payload = SubscriptionCountsJson::from(new SubscriptionTalliesModel(
            [12 => 3],
            [12 => 40, 8 => 5],
            ['favorites' => 8, 'kept' => 2, 'shared' => 6, 'viewed' => 41, 'liked' => 3],
            new UnreadTotalsModel(7, [3 => 2], ['bluesky' => 5], ['bluesky' => 2], 3, ['tags' => 0, 'feeds' => 0]),
            [],
            YourStreamTallyModel::available(4, 9),
        ));

        self::assertSame([
            'subscriptions' => [
                ['id' => 12, 'unreadCount' => 3, 'entryCount' => 40],
                ['id' => 8, 'unreadCount' => 0, 'entryCount' => 5],
            ],
            'favoritesCount' => 8,
            'keptCount' => 2,
            'sharedCount' => 6,
            'likedCount' => 3,
            'viewedCount' => 41,
            'unreadTotals' => [
                'allItems' => 7,
                'forYou' => 3,
                'tags' => [['id' => 3, 'unreadCount' => 2]],
                'networks' => [['network' => 'bluesky', 'unreadCount' => 5, 'profilesUnreadCount' => 2]],
                'groups' => ['tags' => 0, 'feeds' => 0],
            ],
            'notifications' => [],
            'yourStream' => ['available' => true, 'unreadCount' => 4, 'entryCount' => 9],
        ], $payload);
    }

    public function testAnEmptyAccountMapsToEmptySubscriptionsAndZeroTotals(): void
    {
        $payload = SubscriptionCountsJson::from(SubscriptionTallies::buildEmpty());

        self::assertSame([], $payload['subscriptions']);
        self::assertSame(0, $payload['favoritesCount']);
        self::assertSame(0, $payload['unreadTotals']['allItems']);
        self::assertSame(0, $payload['unreadTotals']['forYou']);
        self::assertSame(['available' => false, 'unreadCount' => 0, 'entryCount' => 0], $payload['yourStream']);
    }

    public function testCarriesNotificationCounts(): void
    {
        $payload = SubscriptionCountsJson::from(SubscriptionTallies::buildEmpty(['mastodon' => 2, 'bluesky' => 1]));

        self::assertSame([
            ['network' => 'bluesky', 'unseenCount' => 1],
            ['network' => 'mastodon', 'unseenCount' => 2],
        ], $payload['notifications']);
    }
}
