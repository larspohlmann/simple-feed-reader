<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Feed\PrivateFeedKind;

use App\Entity\Feed;
use App\Enum\SocialFeedKind;

/** Implemented in Social/Social, which already depends on this module through Library/Subscription. */
interface PrivateFeedKindInterface
{
    /** @return SocialFeedKind|null null for a feed that is no private social feed */
    public function findKind(Feed $feed): ?SocialFeedKind;
}
