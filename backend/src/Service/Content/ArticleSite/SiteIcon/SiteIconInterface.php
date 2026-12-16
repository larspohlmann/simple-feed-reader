<?php

declare(strict_types=1);

namespace App\Service\Content\ArticleSite\SiteIcon;

interface SiteIconInterface
{
    /** The declared icon, else the host's known or default one; null when the page URL has no host. Stores nothing. */
    public function resolveIcon(string $pageUrl, ?string $declaredIcon): ?string;

    /** Shows the icon, if any, to every user with an article on that host: never call it for a page one user opened. */
    public function rememberIcon(string $pageUrl, ?string $icon): void;

    /** The icon stored for the URL's host; never fetches. */
    public function findKnownIcon(string $url): ?string;
}
