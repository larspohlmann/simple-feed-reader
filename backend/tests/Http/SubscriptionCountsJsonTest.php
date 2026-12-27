<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\SubscriptionCountsJson;
use App\Repository\SubscriptionEntryTally;
use App\Service\Library\Subscription\Model\SubscriptionTalliesModel;
use App\Service\Library\Subscription\Model\UnreadTotalsModel;
use App\Tests\Support\SubscriptionTallies;
use PHPUnit\Framework\TestCase;

final class SubscriptionCountsJsonTest extends TestCase
{
    public function testMapsUnreadAndEntryCountsAndSidebarTotals(): void
    {
        $payload = SubscriptionCountsJson::from(new SubscriptionTalliesModel(
            [12 => 3],
            [12 => new SubscriptionEntryTally(40, 977), 8 => new SubscriptionEntryTally(5, 312)],
            ['favorites' => 8, 'kept' => 2, 'shared' => 6, 'viewed' => 41, 'liked' => 3],
            new UnreadTotalsModel(7, [3 => 2], ['bluesky' => 5], ['bluesky' => 2], ['tags' => 0, 'feeds' => 0]),
        ));

        self::assertSame([
            'subscriptions' => [
                ['id' => 12, 'unreadCount' => 3, 'entryCount' => 40, 'newestEntryId' => 977],
                ['id' => 8, 'unreadCount' => 0, 'entryCount' => 5, 'newestEntryId' => 312],
            ],
            'favoritesCount' => 8,
            'keptCount' => 2,
            'sharedCount' => 6,
            'likedCount' => 3,
            'viewedCount' => 41,
            'unreadTotals' => [
                'allItems' => 7,
                'tags' => [['id' => 3, 'unreadCount' => 2]],
                'networks' => [['network' => 'bluesky', 'unreadCount' => 5, 'profilesUnreadCount' => 2]],
                'groups' => ['tags' => 0, 'feeds' => 0],
            ],
        ], $payload);
    }

    public function testAnEmptyAccountMapsToEmptySubscriptionsAndZeroTotals(): void
    {
        $payload = SubscriptionCountsJson::from(SubscriptionTallies::buildEmpty());

        self::assertSame([], $payload['subscriptions']);
        self::assertSame(0, $payload['favoritesCount']);
        self::assertSame(0, $payload['unreadTotals']['allItems']);
    }
}
