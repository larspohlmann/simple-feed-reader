<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Support;

use App\Service\Foundation\Text\Support\Whitespace;
use App\Service\Foundation\Text\Support\WordBoundary;

final class SummaryText
{
    private const string THINKING_OPENS = '<think>';
    private const string THINKING_CLOSES = '</think>';

    private function __construct()
    {
    }

    /** The text on one line, cut at the last whole word within SummaryLength::MAX_SOURCE_CHARS. */
    public static function fromSource(string $source): string
    {
        $collapsed = Whitespace::collapse(mb_scrub($source, 'UTF-8'));
        $aWordEndsAtTheLimit = ' ' === mb_substr($collapsed, SummaryLength::MAX_SOURCE_CHARS, 1);

        return $aWordEndsAtTheLimit
            ? mb_substr($collapsed, 0, SummaryLength::MAX_SOURCE_CHARS)
            : WordBoundary::cut($collapsed, SummaryLength::MAX_SOURCE_CHARS);
    }

    /**
     * The answer without the leading `<think>` block a local reasoning model writes when it has no reasoning channel;
     * empty while that block is still being written.
     */
    public static function fromAnswer(string $answer): string
    {
        $trimmed = trim($answer);
        if (self::isInsideALeadingThinkingBlock($trimmed)) {
            return '';
        }

        return trim(preg_replace('#^<think>.*?</think>#su', '', $trimmed, 1) ?? $trimmed);
    }

    public static function countWords(string $text): int
    {
        return (int) preg_match_all('/\S+/u', mb_scrub($text, 'UTF-8'));
    }

    private static function isInsideALeadingThinkingBlock(string $answer): bool
    {
        return str_starts_with(self::THINKING_OPENS, $answer)
            || (str_starts_with($answer, self::THINKING_OPENS) && !str_contains($answer, self::THINKING_CLOSES));
    }
}
