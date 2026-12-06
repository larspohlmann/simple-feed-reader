<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute\Support;

use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;
use App\Service\Library\Mute\Exception\MutedTermTooVagueException;
use App\Service\Library\Mute\Support\MutedTermText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MutedTermTextTest extends TestCase
{
    public function testSummaryHtmlIsReadAsText(): void
    {
        self::assertSame('paid & locked', MutedTermText::buildEntrySummary('<p>Paid &amp; locked</p>'));
    }

    public function testAMissingSummaryIsEmpty(): void
    {
        self::assertSame('', MutedTermText::buildEntrySummary(null));
    }

    public function testAStarCommitsToTheFirstStartOfItsLeadingPiece(): void
    {
        // PCRE counts its backtrack limit per start, so only the pattern shows the start retry is gone.
        self::assertStringStartsWith(
            '/(?<![\p{L}\p{N}])a(*COMMIT)',
            MutedTermText::buildWordsPattern('a*zq'),
        );
        self::assertStringStartsWith('/(*COMMIT)', MutedTermText::buildWordsPattern('*zq'));
        self::assertStringNotContainsString('(*COMMIT)', MutedTermText::buildWordsPattern('a?zq'));
    }

    public function testARunOfStarsIsOneStar(): void
    {
        self::assertSame(MutedTermText::buildWordsPattern('ab*cd'), MutedTermText::buildWordsPattern('ab**cd'));
        self::assertSame(MutedTermText::buildTitlePattern('ab*cd'), MutedTermText::buildTitlePattern('ab***cd'));
    }

    public function testATrailingStarImposesNothing(): void
    {
        self::assertSame(1, preg_match(MutedTermText::buildTitlePattern('breaking: *'), 'breaking: storm'));
        self::assertSame(1, preg_match(MutedTermText::buildTitlePattern('breaking: *'), 'breaking: '));
        self::assertSame(0, preg_match(MutedTermText::buildTitlePattern('breaking: *'), 'not breaking: storm'));
        self::assertSame(1, preg_match(MutedTermText::buildWordsPattern('trump*'), 'trumpism'));
        self::assertSame(0, preg_match(MutedTermText::buildWordsPattern('trump*'), 'antitrumpism'));
    }

    #[DataProvider('longestLiterals')]
    public function testFindLongestLiteral(string $needle, string $expected): void
    {
        self::assertSame($expected, MutedTermText::findLongestLiteral($needle));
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
        self::assertSame('alice@mastodon.social', MutedTermText::normalizeAccount('@Alice@Mastodon.Social'));
    }

    #[DataProvider('handles')]
    public function testIsHandle(string $value, bool $expected): void
    {
        self::assertSame($expected, MutedTermText::isHandle($value));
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
        self::assertSame($expected, MutedTermText::findPrefilterFragment($needle));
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

    public function testACategoryTermNormalisesLikeATitle(): void
    {
        self::assertSame(
            'sponsored content',
            MutedTermText::requireNormalized(MutedTermKind::Category, '  Sponsored   CONTENT '),
        );
    }

    public function testAVagueCategoryWildcardIsRefused(): void
    {
        $this->expectException(MutedTermTooVagueException::class);

        MutedTermText::requireNormalized(MutedTermKind::Category, 'a*');
    }

    public function testRequireNormalizedFoldsEachKindThroughItsOwnNormaliser(): void
    {
        self::assertSame('fc bayern', MutedTermText::requireNormalized(MutedTermKind::Words, "  FC   Bayern "));
        self::assertSame(
            'alice@a.social',
            MutedTermText::requireNormalized(MutedTermKind::Account, ' @Alice@A.Social '),
        );
        self::assertSame(
            'weekly roundup',
            MutedTermText::requireNormalized(MutedTermKind::Title, "  Weekly \u{A0}  ROUNDUP "),
        );
    }

    #[DataProvider('entryTitles')]
    public function testBuildEntryTitleNormalisesTheTitleAsAWordsTermIs(string $title, string $expected): void
    {
        self::assertSame($expected, MutedTermText::buildEntryTitle($title));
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
    public function testRequireNormalizedRejectsABlankTermAndAControlCharacter(MutedTermKind $kind, string $term): void
    {
        $this->expectException(InvalidMutedTermException::class);

        MutedTermText::requireNormalized($kind, $term);
    }

    /** @return iterable<string, array{MutedTermKind, string}> */
    public static function invalidTerms(): iterable
    {
        yield 'empty words' => [MutedTermKind::Words, ''];
        yield 'whitespace-only title' => [MutedTermKind::Title, " \u{A0} "];
        yield 'title with a tab' => [MutedTermKind::Title, "a\tb"];
        yield 'whitespace-only words' => [MutedTermKind::Words, " \u{A0} "];
        yield 'lone at sign' => [MutedTermKind::Account, ' @ '];
        yield 'unit separator' => [MutedTermKind::Words, "a\u{1F}b"];
        yield 'nul' => [MutedTermKind::Words, "a\u{0}b"];
        yield 'tab' => [MutedTermKind::Words, "a\tb"];
        yield 'delete' => [MutedTermKind::Account, "al\u{7F}ice"];
    }

    #[DataProvider('vagueTerms')]
    public function testRequireNormalizedRefusesAWildcardWithoutTwoLettersOrDigits(
        MutedTermKind $kind,
        string $term,
    ): void {
        $this->expectException(MutedTermTooVagueException::class);

        MutedTermText::requireNormalized($kind, $term);
    }

    /** @return iterable<string, array{MutedTermKind, string}> */
    public static function vagueTerms(): iterable
    {
        yield 'a lone star' => [MutedTermKind::Words, '*'];
        yield 'a star between spaces' => [MutedTermKind::Title, '* *'];
        yield 'only wildcards' => [MutedTermKind::Words, '?*'];
        yield 'one letter' => [MutedTermKind::Words, 'a*'];
        yield 'one digit between marks' => [MutedTermKind::Title, '?1?'];
    }

    #[DataProvider('acceptedTerms')]
    public function testRequireNormalizedAcceptsWhatIsNotAVagueWildcard(
        MutedTermKind $kind,
        string $term,
        string $expected,
    ): void {
        self::assertSame($expected, MutedTermText::requireNormalized($kind, $term));
    }

    /** @return iterable<string, array{MutedTermKind, string, string}> */
    public static function acceptedTerms(): iterable
    {
        yield 'two letters and a star' => [MutedTermKind::Words, 'ab*', 'ab*'];
        yield 'a digit and a letter around a mark' => [MutedTermKind::Words, '5?g', '5?g'];
        yield 'a phrase with a star' => [MutedTermKind::Title, 'Breaking: *', 'breaking: *'];
        yield 'punctuation without a wildcard' => [MutedTermKind::Words, '(g+)', '(g+)'];
        yield 'one letter without a wildcard' => [MutedTermKind::Words, 'x', 'x'];
        yield 'an account is not checked' => [MutedTermKind::Account, '*a', '*a'];
    }
}
