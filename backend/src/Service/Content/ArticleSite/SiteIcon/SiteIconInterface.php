<?php

declare(strict_types=1);

namespace App\Service\Content\ArticleSite\SiteIcon;

interface SiteIconInterface
{
    /** The declared icon, else the page host's /favicon.ico; null when the page URL has no host. */
    public function resolveIcon(string $pageUrl, ?string $declaredIcon): ?string;

    /** The icon stored for the URL's host; never fetches. */
    public function findKnownIcon(string $url): ?string;
}
