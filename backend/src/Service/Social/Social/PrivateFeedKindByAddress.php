<?php

declare(strict_types=1);

namespace App\Service\Social\Social;

use App\Entity\Feed;
use App\Enum\SocialFeedKind;
use App\Service\Ingestion\Feed\PrivateFeedKind\PrivateFeedKindInterface;
use App\Service\Social\Social\Support\SocialFeedClassifier;

final readonly class PrivateFeedKindByAddress implements PrivateFeedKindInterface
{
    public function findKind(Feed $feed): ?SocialFeedKind
    {
        return SocialFeedClassifier::parsePrivateAddress($feed)?->kind;
    }
}
