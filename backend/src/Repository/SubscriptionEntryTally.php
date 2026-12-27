<?php

declare(strict_types=1);

namespace App\Repository;

/** How many entries a subscription's lists show, and the id of the last one to arrive: a full feed's count stands still. */
final readonly class SubscriptionEntryTally
{
    public function __construct(
        public int $count,
        public int $newestEntryId,
    ) {
    }
}
