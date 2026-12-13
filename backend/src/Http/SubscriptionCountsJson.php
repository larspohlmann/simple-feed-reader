<?php

declare(strict_types=1);

namespace App\Http;

use App\Enum\SocialNetwork;
use App\Service\Library\Subscription\Model\SubscriptionTalliesModel;

/**
 * The sidebar poll's payload: each subscription's counts and the surface totals, nothing else. A subscription
 * missing from the list has no entries; the client counts it as zero.
 */
final class SubscriptionCountsJson
{
    /**
     * @return array{
     *   subscriptions: list<array{id: int, unreadCount: int, entryCount: int}>,
     *   favoritesCount: int, keptCount: int, sharedCount: int, likedCount: int, viewedCount: int,
     *   notifications: list<array{network: string, unseenCount: int}>,
     *   yourStream: array{available: bool, unreadCount: int, entryCount: int},
     *   unreadTotals: array{
     *     allItems: int,
     *     forYou: int,
     *     tags: list<array{id: int, unreadCount: int}>,
     *     networks: list<array{network: string, unreadCount: int, profilesUnreadCount: int}>
     *   }
     * }
     */
    public static function from(SubscriptionTalliesModel $tallies): array
    {
        $subscriptions = [];
        foreach ($tallies->entryCounts as $id => $entryCount) {
            $subscriptions[] = [
                'id' => $id,
                'unreadCount' => $tallies->unreadCounts[$id] ?? 0,
                'entryCount' => $entryCount,
            ];
        }

        return ['subscriptions' => $subscriptions, ...self::surfaceTotals($tallies)];
    }

    /**
     * @return array{
     *   favoritesCount: int, keptCount: int, sharedCount: int, likedCount: int, viewedCount: int,
     *   notifications: list<array{network: string, unseenCount: int}>,
     *   yourStream: array{available: bool, unreadCount: int, entryCount: int},
     *   unreadTotals: array{
     *     allItems: int,
     *     forYou: int,
     *     tags: list<array{id: int, unreadCount: int}>,
     *     networks: list<array{network: string, unreadCount: int, profilesUnreadCount: int}>
     *   }
     * }
     */
    public static function surfaceTotals(SubscriptionTalliesModel $tallies): array
    {
        return [
            'favoritesCount' => $tallies->flagCounts['favorites'],
            'keptCount' => $tallies->flagCounts['kept'],
            'sharedCount' => $tallies->flagCounts['shared'],
            'likedCount' => $tallies->flagCounts['liked'],
            'viewedCount' => $tallies->flagCounts['viewed'],
            'unreadTotals' => UnreadTotalsJson::from($tallies->unreadTotals),
            'notifications' => self::notificationCounts($tallies->notificationsUnseen),
            'yourStream' => [
                'available' => $tallies->yourStream->available,
                'unreadCount' => $tallies->yourStream->unreadCount,
                'entryCount' => $tallies->yourStream->entryCount,
            ],
        ];
    }

    /**
     * @param array<string, int> $unseenByNetwork
     * @return list<array{network: string, unseenCount: int}>
     */
    private static function notificationCounts(array $unseenByNetwork): array
    {
        $counts = [];
        foreach (SocialNetwork::cases() as $network) {
            if (isset($unseenByNetwork[$network->value])) {
                $counts[] = ['network' => $network->value, 'unseenCount' => $unseenByNetwork[$network->value]];
            }
        }

        return $counts;
    }
}
