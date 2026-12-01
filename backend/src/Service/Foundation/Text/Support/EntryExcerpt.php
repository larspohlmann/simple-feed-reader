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
    public const int POST_MAX_LENGTH = 3000;
    private const int MAX_LENGTH = 500;

    public static function fromSummaryOrContent(?string $summary, ?string $contentHtml): string
    {
        return self::plainText($summary) ?? self::plainText($contentHtml) ?? '';
    }

    public static function fromPost(?string $summary, ?string $contentHtml): string
    {
        $text = trim((string) $summary);
        if ($text !== '') {
            return $text;
        }

        return WordBoundary::clipped(EntryPlainText::linesFromHtml($contentHtml) ?? '', self::POST_MAX_LENGTH);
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
