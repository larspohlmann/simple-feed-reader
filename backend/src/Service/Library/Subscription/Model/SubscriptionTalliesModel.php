<?php

declare(strict_types=1);

namespace App\Service\Library\Subscription\Model;

use App\Repository\SubscriptionEntryTally;

final readonly class SubscriptionTalliesModel
{
    /**
     * @param array<int, int> $unreadCounts subscription id => unread
     * @param array<int, SubscriptionEntryTally> $entryTallies by subscription id
     * @param array{favorites: int, kept: int, shared: int, viewed: int, liked: int} $flagCounts
     */
    public function __construct(
        public array $unreadCounts,
        public array $entryTallies,
        public array $flagCounts,
        public UnreadTotalsModel $unreadTotals,
    ) {
    }
}
