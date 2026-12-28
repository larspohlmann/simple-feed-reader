<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Feed\PrivateFeedKind;

use App\Entity\Feed;
use App\Enum\SocialFeedKind;

interface PrivateFeedKindInterface
{
    public function findKind(Feed $feed): ?SocialFeedKind;
}
