<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Support;

use App\Enum\MutedTermKind;
use App\Service\Foundation\Text\Support\PlainText;
use App\Service\Foundation\Text\Support\Whitespace;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;
use App\Service\Library\Mute\Exception\MutedTermTooVagueException;

final class MutedTermText
{
    private const string WORD_CHARACTER = '[\p{L}\p{N}]';
    private const string FIELD_SEPARATOR = "\u{1F}";
    private const string WILDCARD_PATTERN = '/[*?]/';
    private const string LETTER_OR_DIGIT_PATTERN = '/[\p{L}\p{N}]/u';
    private const int MIN_LETTERS_WITH_WILDCARD = 2;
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
        if (MutedTermKind::Account !== $kind) {
            self::requireSubstance($normalized);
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
        return '' !== $needle
            && str_contains($entryWords, self::findLongestLiteral($needle))
            && self::hasFieldMatching($entryWords, self::buildWordsPattern($needle));
    }

    public static function hasFieldMatching(string $entryWords, string $wordsPattern): bool
    {
        foreach (explode(self::FIELD_SEPARATOR, $entryWords) as $field) {
            if (1 === preg_match($wordsPattern, $field)) {
                return true;
            }
        }

        return false;
    }

    /** Each end of the needle that is a letter or digit must meet a word edge; a punctuated or wildcard end matches anywhere. */
    public static function buildWordsPattern(string $needle): string
    {
        $word = self::WORD_CHARACTER;
        $before = 1 === preg_match('/^' . $word . '/u', $needle) ? '(?<!' . $word . ')' : '';
        $after = 1 === preg_match('/' . $word . '$/u', $needle) ? '(?!' . $word . ')' : '';

        return '/' . $before . self::buildBody($needle, $after) . '/u';
    }

    public static function buildTitlePattern(string $needle): string
    {
        return '/^' . self::buildBody($needle, '$') . '/u';
    }

    public static function isTooVague(string $normalizedWords): bool
    {
        return self::hasWildcard($normalizedWords)
            && preg_match_all(self::LETTER_OR_DIGIT_PATTERN, $normalizedWords) < self::MIN_LETTERS_WITH_WILDCARD;
    }

    public static function hasWildcard(string $needle): bool
    {
        return 1 === preg_match(self::WILDCARD_PATTERN, $needle);
    }

    public static function findLongestLiteral(string $needle): string
    {
        return self::pickLongest(self::splitLiterals($needle)) ?? '';
    }

    public static function findPrefilterFragment(string $needle): ?string
    {
        $runs = [];
        foreach (self::splitLiterals($needle) as $literal) {
            preg_match_all(self::PREFILTER_RUN_PATTERN, $literal, $matches);
            array_push($runs, ...$matches[0]);
        }

        return self::pickLongest($runs);
    }

    private static function requireSubstance(string $normalizedWords): void
    {
        if (self::isTooVague($normalizedWords)) {
            throw new MutedTermTooVagueException(
                'A term with a wildcard needs at least two letters or digits besides it.',
            );
        }
    }

    private static function buildBody(string $needle, string $closing): string
    {
        // A vague term stored before wildcards existed keeps matching literally rather than muting everything.
        return self::isTooVague($needle)
            ? preg_quote($needle, '/') . $closing
            : self::buildWildcardBody($needle, $closing);
    }

    private static function buildWildcardBody(string $needle, string $closing): string
    {
        $segments = explode('*', preg_replace('/\*+/', '*', $needle) ?? $needle);
        $last = array_key_last($segments);
        $any = self::buildSeparatorClass();
        // Sound only per field (hasFieldMatching): a tail failing from the leftmost start fails from every later one.
        $body = self::buildSegment($segments[0]) . (0 === $last ? '' : '(*COMMIT)');
        for ($index = 1; $index <= $last; ++$index) {
            $tail = $index === $last ? $closing : '';
            $body .= '' === $segments[$index]
                ? $any . '*' . $tail
                : '(?>' . $any . '*?' . self::buildSegment($segments[$index]) . $tail . ')';
        }

        return 0 === $last ? $body . $closing : $body;
    }

    private static function buildSegment(string $segment): string
    {
        return implode(self::buildSeparatorClass(), array_map(
            static fn (string $piece): string => preg_quote($piece, '/'),
            explode('?', $segment),
        ));
    }

    private static function buildSeparatorClass(): string
    {
        return '[^' . preg_quote(self::FIELD_SEPARATOR, '/') . ']';
    }

    /** @return list<string> */
    private static function splitLiterals(string $needle): array
    {
        return preg_split(self::WILDCARD_PATTERN, $needle) ?: [$needle];
    }

    /** @param list<string> $candidates */
    private static function pickLongest(array $candidates): ?string
    {
        $longest = null;
        foreach ($candidates as $candidate) {
            if (null === $longest || strlen($candidate) > strlen($longest)) {
                $longest = $candidate;
            }
        }

        return $longest;
    }

    private function __construct()
    {
    }
}
