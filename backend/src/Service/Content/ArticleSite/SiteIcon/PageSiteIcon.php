<?php

declare(strict_types=1);

namespace App\Service\Content\ArticleSite\SiteIcon;

final readonly class PageSiteIcon implements SiteIconInterface
{
    public function resolveIcon(string $pageUrl, ?string $declaredIcon): ?string
    {
        if (null !== $declaredIcon) {
            return $declaredIcon;
        }

        $host = parse_url($pageUrl, \PHP_URL_HOST);
        if (!\is_string($host) || '' === $host) {
            return null;
        }

        return 'https://' . $host . '/favicon.ico';
    }

    public function rememberIcon(string $pageUrl, ?string $icon): void
    {
    }

    public function findKnownIcon(string $url): ?string
    {
        return null;
    }
}
