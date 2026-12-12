<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Support;

use App\Service\Foundation\Text\Support\Whitespace;
use App\Service\Foundation\Text\Support\WordBoundary;

final class SummaryText
{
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

    /** The answer without the leading `<think>` block a local reasoning model writes when it has no reasoning channel. */
    public static function fromAnswer(string $answer): string
    {
        return trim(preg_replace('#^\s*<think>.*?</think>#su', '', $answer, 1) ?? $answer);
    }

    public static function countWords(string $text): int
    {
        return (int) preg_match_all('/\S+/u', mb_scrub($text, 'UTF-8'));
    }
}
