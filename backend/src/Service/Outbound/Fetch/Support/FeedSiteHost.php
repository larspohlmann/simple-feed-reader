<?php

declare(strict_types=1);

namespace App\Service\Outbound\Fetch\Support;

use App\Entity\Feed;
use App\Service\Foundation\Url\Support\FeedWebsite;

final class FeedSiteHost
{
    public static function findHost(Feed $feed): ?string
    {
        $website = FeedWebsite::resolveWebsite($feed->getUrl(), $feed->getSiteUrl());

        return $website === null ? null : HostKey::tryForUrl($website);
    }

    private function __construct()
    {
    }
}
