<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\SubscriptionTag;

/**
 * A tag attached to a subscription, referenced by name rather than id — the
 * restore re-creates or looks up tags before wiring subscriptions, so ids
 * from the source account are meaningless on the target.
 */
final readonly class SubscriptionTagReference
{
    public function __construct(
        public string $name,
        public int $position,
    ) {
    }

    public static function fromSubscriptionTag(SubscriptionTag $subscriptionTag): self
    {
        return new self(name: $subscriptionTag->getTag()->getName(), position: $subscriptionTag->getPosition());
    }
}
