<?php

declare(strict_types=1);

namespace App\Service\Social\BlueskyPost\Support;

use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Foundation\Text\Support\HtmlAnchor;
use App\Service\Foundation\Text\Support\HtmlEscape;
use App\Service\Foundation\Text\Support\ParagraphedText;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use App\Service\Foundation\Url\Support\TrackingFreeUrl;

/** A Bluesky post's text as HTML: its facets linked by their UTF-8 byte ranges, everything else escaped. */
final class BlueskyRichText
{
    private const string LINK = 'app.bsky.richtext.facet#link';
    private const string MENTION = 'app.bsky.richtext.facet#mention';
    private const string TAG = 'app.bsky.richtext.facet#tag';
    private const string HASHTAG = BlueskyWeb::URL . '/hashtag/';

    /**
     * @param list<JsonNodeModel> $facets
     * @param list<string> $spelledOutUrls a link facet to one shows its full URL unlinked, as Bluesky's RSS spells it
     */
    public static function asHtml(string $text, array $facets, array $spelledOutUrls = []): ?string
    {
        if ('' === trim($text)) {
            return null;
        }

        $html = '';
        $offset = 0;
        foreach (self::usableSpans($text, $facets) as [$start, $end, $href]) {
            $slice = substr($text, $start, $end - $start);
            $html .= HtmlEscape::text(substr($text, $offset, $start - $offset))
                . (self::isSpelledOut($href, $spelledOutUrls) ? HtmlEscape::text($href) : self::link($href, $slice));
            $offset = $end;
        }
        $html .= HtmlEscape::text(substr($text, $offset));

        return ParagraphedText::asHtml($html, static fn (string $line): string => $line);
    }

    /**
     * @param list<JsonNodeModel> $facets
     * @param list<string> $spelledOutUrls
     */
    public static function hasLinkingFacet(array $facets, array $spelledOutUrls = []): bool
    {
        foreach ($facets as $facet) {
            $href = self::resolveHref($facet->first('features'));
            if (null !== $href && !self::isSpelledOut($href, $spelledOutUrls)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<JsonNodeModel> $facets
     *
     * @return list<array{int, int, string}> in text order, an overlapping one dropped
     */
    private static function usableSpans(string $text, array $facets): array
    {
        $spans = [];
        foreach ($facets as $facet) {
            $span = self::parseSpan($text, $facet);
            if (null !== $span) {
                $spans[] = $span;
            }
        }
        usort($spans, static fn (array $left, array $right): int => $left[0] <=> $right[0]);

        $kept = [];
        $reached = 0;
        foreach ($spans as $span) {
            if ($span[0] >= $reached) {
                $kept[] = $span;
                $reached = $span[1];
            }
        }

        return $kept;
    }

    /** @return array{int, int, string}|null */
    private static function parseSpan(string $text, JsonNodeModel $facet): ?array
    {
        $index = $facet->node('index');
        $start = $index->int('byteStart');
        $end = $index->int('byteEnd');
        $href = self::resolveHref($facet->first('features'));
        if (null === $start || null === $end || null === $href || $start < 0 || $end <= $start) {
            return null;
        }
        // A range past the text, or one splitting a character, is not a range of this text.
        if ($end > \strlen($text) || !mb_check_encoding(substr($text, $start, $end - $start), 'UTF-8')) {
            return null;
        }

        return [$start, $end, $href];
    }

    private static function resolveHref(JsonNodeModel $feature): ?string
    {
        return match ($feature->type()) {
            self::LINK => AbsoluteHttpUrl::keepIfAbsolute($feature->string('uri')),
            self::MENTION => self::buildProfileUrl($feature->string('did')),
            self::TAG => self::buildHashtagUrl($feature->string('tag')),
            default => null,
        };
    }

    private static function buildProfileUrl(?string $did): ?string
    {
        return null === $did ? null : BlueskyWeb::profileUrl($did);
    }

    private static function buildHashtagUrl(?string $tag): ?string
    {
        return null === $tag ? null : self::HASHTAG . rawurlencode($tag);
    }

    /** @param list<string> $spelledOutUrls */
    private static function isSpelledOut(string $href, array $spelledOutUrls): bool
    {
        $cleaned = TrackingFreeUrl::stripTracking($href);
        foreach ($spelledOutUrls as $url) {
            if (TrackingFreeUrl::stripTracking($url) === $cleaned) {
                return true;
            }
        }

        return false;
    }

    /** A link must stay on one line: ParagraphedText splits at every line break. */
    private static function link(string $href, string $slice): string
    {
        return HtmlAnchor::to($href, str_replace(["\r\n", "\r", "\n"], ' ', $slice));
    }

    private function __construct()
    {
    }
}
