<?php

declare(strict_types=1);

namespace App\Repository;

/** The entries a subscription's lists show: how many, and the last to arrive, as a full feed's count stands still. */
final readonly class SubscriptionEntryTally
{
    public function __construct(
        public int $count,
        public int $newestEntryId,
    ) {
    }
}
