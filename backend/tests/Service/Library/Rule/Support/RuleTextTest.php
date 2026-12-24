<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule\Support;

use App\Enum\RuleConditionKind;
use App\Service\Library\Rule\Exception\InvalidRuleException;
use App\Service\Library\Rule\Exception\RuleTooVagueException;
use App\Service\Library\Rule\Support\RuleText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RuleTextTest extends TestCase
{
    public function testSummaryHtmlIsReadAsText(): void
    {
        self::assertSame('paid & locked', RuleText::buildEntrySummary('<p>Paid &amp; locked</p>'));
    }

    public function testAMissingSummaryIsEmpty(): void
    {
        self::assertSame('', RuleText::buildEntrySummary(null));
    }

    public function testAStarCommitsToTheFirstStartOfItsLeadingPiece(): void
    {
        // PCRE counts its backtrack limit per start, so only the pattern shows the start retry is gone.
        self::assertStringStartsWith(
            '/(?<![\p{L}\p{N}])a(*COMMIT)',
            RuleText::buildWordsPattern('a*zq'),
        );
        self::assertStringStartsWith('/(*COMMIT)', RuleText::buildWordsPattern('*zq'));
        self::assertStringNotContainsString('(*COMMIT)', RuleText::buildWordsPattern('a?zq'));
    }

    public function testARunOfStarsIsOneStar(): void
    {
        self::assertSame(RuleText::buildWordsPattern('ab*cd'), RuleText::buildWordsPattern('ab**cd'));
        self::assertSame(RuleText::buildTitlePattern('ab*cd'), RuleText::buildTitlePattern('ab***cd'));
    }

    public function testATrailingStarImposesNothing(): void
    {
        self::assertSame(1, preg_match(RuleText::buildTitlePattern('breaking: *'), 'breaking: storm'));
        self::assertSame(1, preg_match(RuleText::buildTitlePattern('breaking: *'), 'breaking: '));
        self::assertSame(0, preg_match(RuleText::buildTitlePattern('breaking: *'), 'not breaking: storm'));
        self::assertSame(1, preg_match(RuleText::buildWordsPattern('trump*'), 'trumpism'));
        self::assertSame(0, preg_match(RuleText::buildWordsPattern('trump*'), 'antitrumpism'));
    }

    #[DataProvider('longestLiterals')]
    public function testFindLongestLiteral(string $needle, string $expected): void
    {
        self::assertSame($expected, RuleText::findLongestLiteral($needle));
    }

    /** @return iterable<string, array{string, string}> */
    public static function longestLiterals(): iterable
    {
        yield 'the longest piece wins' => ['elon * reports', ' reports'];
        yield 'a lone star has none' => ['*', ''];
        yield 'no wildcard is the whole needle' => ['fc bayern', 'fc bayern'];
    }

    public function testNormalizeAccountDropsOneLeadingAtAndLowercases(): void
    {
        self::assertSame('alice@mastodon.social', RuleText::normalizeAccount('@Alice@Mastodon.Social'));
    }

    #[DataProvider('handles')]
    public function testIsHandle(string $value, bool $expected): void
    {
        self::assertSame($expected, RuleText::isHandle($value));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function handles(): iterable
    {
        yield 'bare name' => ['alice', true];
        yield 'qualified' => ['alice@mastodon.social', true];
        yield 'bluesky' => ['alice.bsky.social', true];
        yield 'empty' => ['', false];
        yield 'did' => ['did:plc:abc', false];
        yield 'space' => ['alice bob', false];
        yield 'bare at' => ['@', false];
        yield 'no instance' => ['alice@', false];
    }

    #[DataProvider('fragments')]
    public function testFindPrefilterFragment(string $needle, ?string $expected): void
    {
        self::assertSame($expected, RuleText::findPrefilterFragment($needle));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function fragments(): iterable
    {
        yield 'punctuation stays' => ['(g+)', '(g+)'];
        yield 'non-ascii edge is cut' => ['überwachung', 'berwachung'];
        yield 'only non-ascii' => ['日本', null];
        yield 'single character' => ['ü', null];
        yield 'whitespace splits runs' => ['elon musk', 'elon'];
        yield 'ampersand splits runs' => ['at&t x', 'at'];
        yield 'entity characters split runs' => ["it's fine", 'fine'];
        yield 'phrase keeps its longest word' => ['new in symfony', 'symfony'];
        yield 'longest run wins' => ['ab cdef gh', 'cdef'];
        yield 'a tie keeps the first run' => ['ab cd', 'ab'];
        yield 'a leading star is not part of the run' => ['*coin', 'coin'];
        yield 'a star splits the runs' => ['bitc*oin', 'bitc'];
        yield 'only wildcards have no run' => ['??', null];
        yield 'a star after punctuation is cut' => ['(g+)*', '(g+)'];
    }

    public function testACategoryRuleNormalisesLikeATitle(): void
    {
        self::assertSame(
            'sponsored content',
            RuleText::requireNormalized(RuleConditionKind::Category, '  Sponsored   CONTENT '),
        );
    }

    public function testAVagueCategoryWildcardIsRefused(): void
    {
        $this->expectException(RuleTooVagueException::class);

        RuleText::requireNormalized(RuleConditionKind::Category, 'a*');
    }

    public function testRequireNormalizedFoldsEachKindThroughItsOwnNormaliser(): void
    {
        self::assertSame('fc bayern', RuleText::requireNormalized(RuleConditionKind::Words, "  FC   Bayern "));
        self::assertSame(
            'alice@a.social',
            RuleText::requireNormalized(RuleConditionKind::Account, ' @Alice@A.Social '),
        );
        self::assertSame(
            'weekly roundup',
            RuleText::requireNormalized(RuleConditionKind::Title, "  Weekly \u{A0}  ROUNDUP "),
        );
    }

    #[DataProvider('entryTitles')]
    public function testBuildEntryTitleNormalisesTheTitleAsAWordsTermIs(string $title, string $expected): void
    {
        self::assertSame($expected, RuleText::buildEntryTitle($title));
    }

    /** @return iterable<string, array{string, string}> */
    public static function entryTitles(): iterable
    {
        yield 'case folds' => ['Weekly ROUNDUP', 'weekly roundup'];
        yield 'whitespace collapses and trims' => ["  Weekly \t\n Roundup  ", 'weekly roundup'];
        yield 'decomposed composes' => ["U\u{308}ber alles", 'über alles'];
        yield 'entities decode' => ['Q&amp;A', 'q&a'];
    }

    #[DataProvider('invalidTerms')]
    public function testRequireNormalizedRejectsABlankTermAndAControlCharacter(
        RuleConditionKind $kind,
        string $term,
    ): void {
        $this->expectException(InvalidRuleException::class);

        RuleText::requireNormalized($kind, $term);
    }

    /** @return iterable<string, array{RuleConditionKind, string}> */
    public static function invalidTerms(): iterable
    {
        yield 'empty words' => [RuleConditionKind::Words, ''];
        yield 'whitespace-only title' => [RuleConditionKind::Title, " \u{A0} "];
        yield 'title with a tab' => [RuleConditionKind::Title, "a\tb"];
        yield 'whitespace-only words' => [RuleConditionKind::Words, " \u{A0} "];
        yield 'lone at sign' => [RuleConditionKind::Account, ' @ '];
        yield 'unit separator' => [RuleConditionKind::Words, "a\u{1F}b"];
        yield 'nul' => [RuleConditionKind::Words, "a\u{0}b"];
        yield 'tab' => [RuleConditionKind::Words, "a\tb"];
        yield 'delete' => [RuleConditionKind::Account, "al\u{7F}ice"];
    }

    #[DataProvider('vagueTerms')]
    public function testRequireNormalizedRefusesAWildcardWithoutTwoLettersOrDigits(
        RuleConditionKind $kind,
        string $rule,
    ): void {
        $this->expectException(RuleTooVagueException::class);

        RuleText::requireNormalized($kind, $rule);
    }

    /** @return iterable<string, array{RuleConditionKind, string}> */
    public static function vagueTerms(): iterable
    {
        yield 'a lone star' => [RuleConditionKind::Words, '*'];
        yield 'a star between spaces' => [RuleConditionKind::Title, '* *'];
        yield 'only wildcards' => [RuleConditionKind::Words, '?*'];
        yield 'one letter' => [RuleConditionKind::Words, 'a*'];
        yield 'one digit between marks' => [RuleConditionKind::Title, '?1?'];
    }

    #[DataProvider('acceptedTerms')]
    public function testRequireNormalizedAcceptsWhatIsNotAVagueWildcard(
        RuleConditionKind $kind,
        string $rule,
        string $expected,
    ): void {
        self::assertSame($expected, RuleText::requireNormalized($kind, $rule));
    }

    /** @return iterable<string, array{RuleConditionKind, string, string}> */
    public static function acceptedTerms(): iterable
    {
        yield 'two letters and a star' => [RuleConditionKind::Words, 'ab*', 'ab*'];
        yield 'a digit and a letter around a mark' => [RuleConditionKind::Words, '5?g', '5?g'];
        yield 'a phrase with a star' => [RuleConditionKind::Title, 'Breaking: *', 'breaking: *'];
        yield 'punctuation without a wildcard' => [RuleConditionKind::Words, '(g+)', '(g+)'];
        yield 'one letter without a wildcard' => [RuleConditionKind::Words, 'x', 'x'];
        yield 'an account is not checked' => [RuleConditionKind::Account, '*a', '*a'];
    }
}
