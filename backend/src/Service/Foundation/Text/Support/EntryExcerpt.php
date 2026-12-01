<?php

declare(strict_types=1);

namespace App\Service\Foundation\Text\Support;

/**
 * A plain-text preview for an entry list row: the summary's text, or the
 * body's, cut to the first MAX_LENGTH characters at a word boundary; a post's
 * whole text instead.
 */
final class EntryExcerpt
{
    private const int MAX_LENGTH = 500;

    public static function fromSummaryOrContent(?string $summary, ?string $contentHtml): string
    {
        return self::plainText($summary) ?? self::plainText($contentHtml) ?? '';
    }

    /** A post's text as its stored snippet holds it, line breaks and all: a post card shows it whole. */
    public static function fromPost(?string $summary, ?string $contentHtml): string
    {
        $text = trim((string) $summary);

        return $text === '' ? self::plainText($contentHtml) ?? '' : $text;
    }

    private static function plainText(?string $html): ?string
    {
        $text = EntryPlainText::fromHtml($html);

        return $text === null ? null : WordBoundary::cut($text, self::MAX_LENGTH);
    }

    private function __construct()
    {
    }
}
