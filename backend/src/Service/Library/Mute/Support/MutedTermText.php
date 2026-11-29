<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Support;

use App\Enum\MutedTermKind;
use App\Service\Foundation\Text\Support\PlainText;
use App\Service\Foundation\Text\Support\Whitespace;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;

final class MutedTermText
{
    private const string WORD_CHARACTER = '[\p{L}\p{N}]';
    private const string FIELD_SEPARATOR = "\u{1F}";
    private const string PREFILTER_RUN_PATTERN = '/[!#-%(-:=?-~]{2,}/';
    private const string HANDLE_PATTERN = '/^[\p{Ll}\p{N}_][\p{Ll}\p{N}_.\-]*(?:@[\p{Ll}\p{N}][\p{Ll}\p{N}.\-]*)?$/u';

    public static function requireNormalized(MutedTermKind $kind, string $term): string
    {
        if (1 === preg_match('/[\x00-\x1F\x7F]/', $term)) {
            throw new InvalidMutedTermException('A muted term holds no control character.');
        }
        $normalized = match ($kind) {
            MutedTermKind::Words, MutedTermKind::Title => self::normalizeWords($term),
            MutedTermKind::Account => self::normalizeAccount($term),
        };
        if ('' === $normalized) {
            throw new InvalidMutedTermException('A muted term is not blank.');
        }

        return $normalized;
    }

    public static function normalizeWords(string $term): string
    {
        $collapsed = Whitespace::collapse($term);
        $composed = \Normalizer::normalize($collapsed, \Normalizer::FORM_C);

        return mb_strtolower(is_string($composed) ? $composed : $collapsed);
    }

    public static function normalizeAccount(string $term): string
    {
        $trimmed = trim($term);

        return mb_strtolower(str_starts_with($trimmed, '@') ? substr($trimmed, 1) : $trimmed);
    }

    public static function buildEntryTitle(string $title): string
    {
        return self::normalizeWords(PlainText::from($title) ?? '');
    }

    public static function buildEntryWords(string $title, ?string $summary): string
    {
        return self::buildEntryTitle($title)
            . self::FIELD_SEPARATOR
            . self::normalizeWords(PlainText::fromHtmlBlocks($summary) ?? '');
    }

    public static function isHandle(string $normalizedAccount): bool
    {
        return 1 === preg_match(self::HANDLE_PATTERN, $normalizedAccount);
    }

    public static function hasWords(string $entryWords, string $needle): bool
    {
        return self::needsWordBoundaries($needle)
            ? self::hasWholeWords($entryWords, $needle)
            : self::hasText($entryWords, $needle);
    }

    /** A needle that starts and ends with a letter or digit matches whole words only. */
    public static function needsWordBoundaries(string $needle): bool
    {
        return 1 === preg_match('/^' . self::WORD_CHARACTER . '/u', $needle)
            && 1 === preg_match('/' . self::WORD_CHARACTER . '$/u', $needle);
    }

    public static function hasWholeWords(string $entryWords, string $needle): bool
    {
        if (!str_contains($entryWords, $needle)) {
            return false;
        }
        $word = self::WORD_CHARACTER;
        $pattern = '/(?<!' . $word . ')' . preg_quote($needle, '/') . '(?!' . $word . ')/u';

        return 1 === preg_match($pattern, $entryWords);
    }

    public static function hasText(string $entryWords, string $needle): bool
    {
        return '' !== $needle && str_contains($entryWords, $needle);
    }

    public static function findPrefilterFragment(string $needle): ?string
    {
        preg_match_all(self::PREFILTER_RUN_PATTERN, $needle, $matches);
        $longest = null;
        foreach ($matches[0] as $run) {
            if (null === $longest || strlen($run) > strlen($longest)) {
                $longest = $run;
            }
        }

        return $longest;
    }

    private function __construct()
    {
    }
}
