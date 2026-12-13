<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest\Support;

use App\Service\Foundation\Html\Support\HtmlDocumentParser;
use App\Service\Outbound\Fetch\Support\HostKey;
use Dom\Element;

final class BodySiteLink
{
    public static function findLink(?string $html, string $siteHost, ?string $entryUrl): ?string
    {
        if ($html === null || trim($html) === '') {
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

    public static function withoutLinkOnlyBlock(string $html, string $href): string
    {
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

    private static function isDeepLinkOnHost(string $href, string $siteHost): bool
    {
        $scheme = parse_url($href, \PHP_URL_SCHEME);
        if (!\is_string($scheme) || !\in_array(strtolower($scheme), ['http', 'https'], true)) {
            return false;
        }

        $path = (string) parse_url($href, \PHP_URL_PATH);

        return HostKey::tryForUrl($href) === $siteHost && $path !== '' && $path !== '/';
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
