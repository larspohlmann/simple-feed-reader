<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\Library\Subscription\Model\SubscriptionTalliesModel;

/**
 * The sidebar poll's payload: each subscription's counts and the sidebar totals, nothing else. A subscription
 * missing from the list has no entries; the client counts it as zero.
 */
final class SubscriptionCountsJson
{
    /**
     * @return array{
     *   subscriptions: list<array{id: int, unreadCount: int, entryCount: int, newestEntryId: int}>,
     *   favoritesCount: int, keptCount: int, sharedCount: int, likedCount: int, viewedCount: int,
     *   unreadTotals: array{
     *     allItems: int,
     *     tags: list<array{id: int, unreadCount: int}>,
     *     networks: list<array{network: string, unreadCount: int, profilesUnreadCount: int}>,
     *     groups: array{tags: int, feeds: int}
     *   }
     * }
     */
    public static function from(SubscriptionTalliesModel $tallies): array
    {
        $subscriptions = [];
        foreach ($tallies->entryTallies as $id => $entries) {
            $subscriptions[] = [
                'id' => $id,
                'unreadCount' => $tallies->unreadCounts[$id] ?? 0,
                'entryCount' => $entries->count,
                'newestEntryId' => $entries->newestEntryId,
            ];
        }

        return ['subscriptions' => $subscriptions, ...self::sidebarTotals($tallies)];
    }

    /**
     * @return array{
     *   favoritesCount: int, keptCount: int, sharedCount: int, likedCount: int, viewedCount: int,
     *   unreadTotals: array{
     *     allItems: int,
     *     tags: list<array{id: int, unreadCount: int}>,
     *     networks: list<array{network: string, unreadCount: int, profilesUnreadCount: int}>,
     *     groups: array{tags: int, feeds: int}
     *   }
     * }
     */
    public static function sidebarTotals(SubscriptionTalliesModel $tallies): array
    {
        return [
            'favoritesCount' => $tallies->flagCounts['favorites'],
            'keptCount' => $tallies->flagCounts['kept'],
            'sharedCount' => $tallies->flagCounts['shared'],
            'likedCount' => $tallies->flagCounts['liked'],
            'viewedCount' => $tallies->flagCounts['viewed'],
            'unreadTotals' => UnreadTotalsJson::from($tallies->unreadTotals),
        ];
    }
}
