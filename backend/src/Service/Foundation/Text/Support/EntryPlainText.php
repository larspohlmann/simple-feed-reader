<?php

declare(strict_types=1);

namespace App\Service\Foundation\Text\Support;

/**
 * Reduces HTML to plain text, rejecting a body that is only a junk token. <img>
 * is replaced with a space first, so an inline image between two words becomes a
 * boundary, not a merge; untruncated — callers cut to their own length.
 */
final class EntryPlainText
{
    private const array JUNK = ['none', 'null', 'undefined', 'nil', 'n/a', '-', '—'];
    private const string IMAGE_PATTERN = '/<img\b[^>]*>/i';

    public static function fromHtml(?string $html): ?string
    {
        return self::rejectJunk(PlainText::fromHtmlBlocks(preg_replace(self::IMAGE_PATTERN, ' ', $html ?? '')));
    }

    /** fromHtml() with each block and line break on a line of its own. */
    public static function linesFromHtml(?string $html): ?string
    {
        $lines = PlainText::linesFromHtmlBlocks(preg_replace(self::IMAGE_PATTERN, ' ', $html ?? ''));

        return self::rejectJunk($lines === [] ? null : implode("\n", $lines));
    }

    /** The plain text cut at a word boundary to at most $maxLength characters; '' when there is none. */
    public static function cut(?string $html, int $maxLength): string
    {
        return WordBoundary::cut(self::fromHtml($html) ?? '', $maxLength);
    }

    private static function rejectJunk(?string $text): ?string
    {
        return $text === null || \in_array(mb_strtolower($text), self::JUNK, true) ? null : $text;
    }

    private function __construct()
    {
    }
}
