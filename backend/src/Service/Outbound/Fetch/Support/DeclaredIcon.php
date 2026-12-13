<?php

declare(strict_types=1);

namespace App\Service\Outbound\Fetch\Support;

use App\Service\Foundation\Url\Support\HttpsImageUrl;
use App\Service\Outbound\Fetch\Pass\PageUrls;
use Dom\HTMLDocument;

/** The icon a page declares in its `<link rel="icon">` tags: the largest one, as an https URL. */
final class DeclaredIcon
{
    public static function findIn(HTMLDocument $document, PageUrls $pageUrls): ?string
    {
        $best = null;
        $bestSize = -1;
        foreach ($document->querySelectorAll('link') as $link) {
            // Matches "icon", "shortcut icon" and "apple-touch-icon".
            if (!str_contains(strtolower(trim($link->getAttribute('rel') ?? '')), 'icon')) {
                continue;
            }
            $resolved = HttpsImageUrl::parseUrl($pageUrls->httpUrl($link->getAttribute('href')));
            if (null === $resolved) {
                continue;
            }

            $size = self::largestSize($link->getAttribute('sizes') ?? '');
            if ($size > $bestSize) {
                $bestSize = $size;
                $best = $resolved;
            }
        }

        return $best;
    }

    /**
     * The largest edge declared in a `sizes` attribute ("32x32 16x16" -> 32).
     * A scalable icon ("any", typically SVG) outranks any raster size; an absent
     * or unparseable attribute scores 0 so a sized icon always wins over it.
     */
    private static function largestSize(string $sizes): int
    {
        $sizes = strtolower(trim($sizes));
        if ('' === $sizes) {
            return 0;
        }
        if (str_contains($sizes, 'any')) {
            return \PHP_INT_MAX;
        }

        $largest = 0;
        foreach (preg_split('/\s+/', $sizes) ?: [] as $token) {
            if (1 === preg_match('/^(\d+)x\d+$/', $token, $matches)) {
                $largest = max($largest, (int) $matches[1]);
            }
        }

        return $largest;
    }

    private function __construct()
    {
    }
}
