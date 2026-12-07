<?php

declare(strict_types=1);

namespace App\Service\Social\Share\Support;

use App\Service\Foundation\Text\Support\HtmlAnchor;
use App\Service\Foundation\Text\Support\HtmlEscape;

/** The trailing "Reposted by …" / "Boosted by …" line: no line without a name, no link without a web page. */
final class ShareAttribution
{
    private const string BOOST_LEAD = 'Boosted by';
    private const string REPOST_LEAD = 'Reposted by';

    public static function boost(?string $name, ?string $profileUrl): string
    {
        return self::buildLine(self::BOOST_LEAD, $name, $profileUrl);
    }

    public static function repost(?string $name, ?string $profileUrl): string
    {
        return self::buildLine(self::REPOST_LEAD, $name, $profileUrl);
    }

    /** Whether a plain-text line of an entry body is this attribution, so it never counts as the sharer's words. */
    public static function isLine(string $line): bool
    {
        return str_starts_with($line, self::BOOST_LEAD . ' ') || str_starts_with($line, self::REPOST_LEAD . ' ');
    }

    private static function buildLine(string $lead, ?string $name, ?string $profileUrl): string
    {
        if (null === $name) {
            return '';
        }
        $sharer = null === $profileUrl ? HtmlEscape::text($name) : HtmlAnchor::to($profileUrl, $name);

        return '<p>' . HtmlEscape::text($lead) . ' ' . $sharer . '</p>';
    }

    private function __construct()
    {
    }
}
