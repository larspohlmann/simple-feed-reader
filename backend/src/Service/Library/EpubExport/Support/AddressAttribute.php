<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Support;

use Dom\Element;
use Uri\Rfc3986\Uri;
use Uri\WhatWg\Url;

final class AddressAttribute
{
    private const string LATER_HASH = '~^[^#]*+#(*SKIP)(*FAIL)|#~';

    /** The host is skipped, as an IPv6 address stands in brackets. */
    private const string OUTSIDE_URI
        = '~^[^:]+://[^/?#]*+(*SKIP)(*FAIL)|%(?![0-9a-f]{2})|[^a-z0-9._\~:/?#@!$&\'()*+,;=%-]~i';

    public static function read(Element $element, string $name): string
    {
        return trim(XmlText::clean($element->getAttribute($name) ?? ''));
    }

    /** EPUB wants a strict URI; feeds hold what a browser forgives. Null when no page would open either way. */
    public static function buildUri(string $address): ?string
    {
        $url = Url::parse($address);
        if ($url === null) {
            return null;
        }
        if (Uri::parse($address) !== null) {
            return $address;
        }

        $uri = preg_replace_callback(
            self::OUTSIDE_URI,
            static fn (array $match): string => rawurlencode($match[0]),
            (string) preg_replace(self::LATER_HASH, '%23', $url->toAsciiString()),
        );

        return $uri === null || Uri::parse($uri) === null ? null : $uri;
    }

    private function __construct()
    {
    }
}
