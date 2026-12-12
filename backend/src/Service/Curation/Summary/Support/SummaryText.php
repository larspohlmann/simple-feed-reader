<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary\Support;

final class SummaryText
{
    private function __construct()
    {
    }

    /** The text on one line, cut at the last whole word within SummaryLength::MAX_SOURCE_CHARS. */
    public static function fromSource(string $source): string
    {
        $scrubbed = mb_scrub($source, 'UTF-8');
        $collapsed = trim(preg_replace('/\s+/u', ' ', $scrubbed) ?? $scrubbed);
        if (mb_strlen($collapsed) <= SummaryLength::MAX_SOURCE_CHARS) {
            return $collapsed;
        }

        $window = mb_substr($collapsed, 0, SummaryLength::MAX_SOURCE_CHARS + 1);
        $lastSpace = mb_strrpos($window, ' ');

        return false === $lastSpace
            ? mb_substr($collapsed, 0, SummaryLength::MAX_SOURCE_CHARS)
            : mb_substr($window, 0, $lastSpace);
    }

    public static function countWords(string $text): int
    {
        return (int) preg_match_all('/\S+/u', mb_scrub($text, 'UTF-8'));
    }
}
