<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest\Support;

use App\Service\Foundation\Html\Support\HtmlDocumentParser;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use App\Service\Outbound\Fetch\Support\HostKey;
use Dom\Element;

final class BodySiteLink
{
    public static function findLink(?string $html, string $siteHost, ?string $entryUrl): ?string
    {
        if ($html === null || trim($html) === '' || stripos($html, $siteHost) === false) {
            return null;
        }

        foreach (HtmlDocumentParser::parseFragment($html)->querySelectorAll('a[href]') as $anchor) {
            $href = (string) $anchor->getAttribute('href');
            if ($href !== $entryUrl && self::isDeepLinkOnHost($href, $siteHost)) {
                return $href;
            }
        }

        return null;
    }

    public static function withoutLinkOnlyBlock(?string $html, string $href): ?string
    {
        if ($html === null || !self::mentionsHref($html, $href)) {
            return $html;
        }

        $body = HtmlDocumentParser::parseFragment($html)->body;
        if ($body === null) {
            return $html;
        }

        $removed = false;
        foreach ($body->querySelectorAll('p, div') as $block) {
            if (self::isLinkOnly($block, $href)) {
                $block->remove();
                $removed = true;
            }
        }

        return $removed ? $body->innerHTML : $html;
    }

    private static function mentionsHref(string $html, string $href): bool
    {
        return str_contains($html, $href) || str_contains($html, htmlspecialchars($href));
    }

    private static function isDeepLinkOnHost(string $href, string $siteHost): bool
    {
        $parts = AbsoluteHttpUrl::parseHostAndPath($href);

        return $parts !== null
            && HostKey::tryForUrl($href) === $siteHost
            && $parts['path'] !== ''
            && $parts['path'] !== '/';
    }

    private static function isLinkOnly(Element $block, string $href): bool
    {
        $anchor = $block->firstElementChild;
        if ($block->childElementCount !== 1 || $anchor?->localName !== 'a' || $anchor->getAttribute('href') !== $href) {
            return false;
        }

        return trim((string) $block->textContent) === trim((string) $anchor->textContent);
    }

    private function __construct()
    {
    }
}
