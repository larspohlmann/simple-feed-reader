<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Support;

use App\Enum\RuleConditionKind;
use App\Service\Foundation\Text\Support\PlainText;
use App\Service\Foundation\Text\Support\Whitespace;
use App\Service\Library\Rule\Exception\InvalidRuleException;
use App\Service\Library\Rule\Exception\RuleTooVagueException;

final class RuleText
{
    private const string WORD_CHARACTER = '[\p{L}\p{N}]';
    private const string WILDCARD_PATTERN = '/[*?]/';
    private const string LETTER_OR_DIGIT_PATTERN = '/' . self::WORD_CHARACTER . '/u';
    private const int MIN_LETTERS_WITH_WILDCARD = 2;
    private const string PREFILTER_RUN_PATTERN = '/[!#-%(-:=?-~]{2,}/';
    private const string HANDLE_PATTERN = '/^[\p{Ll}\p{N}_][\p{Ll}\p{N}_.\-]*(?:@[\p{Ll}\p{N}][\p{Ll}\p{N}.\-]*)?$/u';

    public static function requireNormalized(RuleConditionKind $kind, string $term): string
    {
        if (1 === preg_match('/[\x00-\x1F\x7F]/', $term)) {
            throw new InvalidRuleException('The term of a rule holds no control character.');
        }
        $normalized = match ($kind) {
            RuleConditionKind::Words,
            RuleConditionKind::Title,
            RuleConditionKind::Category => self::normalizeWords($term),
            RuleConditionKind::Account => self::normalizeAccount($term),
        };
        if ('' === $normalized) {
            throw new InvalidRuleException('The term of a rule is not blank.');
        }
        if (RuleConditionKind::Account !== $kind && self::isTooVague($normalized)) {
            throw new RuleTooVagueException('A term with a wildcard needs at least two letters or digits.');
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

    public static function buildEntrySummary(?string $summary): string
    {
        return self::normalizeWords(PlainText::fromHtmlBlocks($summary) ?? '');
    }

    public static function isHandle(string $normalizedAccount): bool
    {
        return 1 === preg_match(self::HANDLE_PATTERN, $normalizedAccount);
    }

    /** A letter or digit at either end of the needle must meet a word edge; any other end matches anywhere. */
    public static function buildWordsPattern(string $needle): string
    {
        $word = self::WORD_CHARACTER;
        $before = 1 === preg_match('/^' . $word . '/u', $needle) ? '(?<!' . $word . ')' : '';
        $after = 1 === preg_match('/' . $word . '$/u', $needle) ? '(?!' . $word . ')' : '';

        return '/' . $before . self::buildBody($needle, $after) . '/us';
    }

    public static function buildTitlePattern(string $needle): string
    {
        return '/^' . self::buildBody($needle, '$') . '/us';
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

    private static function isTooVague(string $normalizedWords): bool
    {
        return 1 === preg_match(self::WILDCARD_PATTERN, $normalizedWords)
            && preg_match_all(self::LETTER_OR_DIGIT_PATTERN, $normalizedWords) < self::MIN_LETTERS_WITH_WILDCARD;
    }

    private static function buildBody(string $needle, string $closing): string
    {
        // A vague term stored before wildcards existed keeps matching literally rather than matching everything.
        return self::isTooVague($needle)
            ? preg_quote($needle, '/') . $closing
            : self::buildWildcardBody($needle, $closing);
    }

    private static function buildWildcardBody(string $needle, string $closing): string
    {
        $segments = explode('*', $needle);
        $last = array_key_last($segments);
        if (0 === $last) {
            return self::buildSegment($segments[0]) . $closing;
        }
        // A tail failing from the leftmost start fails from every later one, so no later start is tried.
        $body = self::buildSegment($segments[0]) . '(*COMMIT)';
        for ($index = 1; $index <= $last; ++$index) {
            if ('' === $segments[$index]) {
                continue;
            }
            $tail = $index === $last ? $closing : '';
            $body .= '(?>.*?' . self::buildSegment($segments[$index]) . $tail . ')';
        }

        return $body;
    }

    private static function buildSegment(string $segment): string
    {
        return implode('.', array_map(
            static fn (string $piece): string => preg_quote($piece, '/'),
            explode('?', $segment),
        ));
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
