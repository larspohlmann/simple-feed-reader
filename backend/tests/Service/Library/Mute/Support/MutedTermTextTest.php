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
    #[DataProvider('wordMatches')]
    public function testHasWordsFollowsTheWholeWordRule(string $term, string $title, bool $expected): void
    {
        $needle = MutedTermText::normalizeWords($term);

        self::assertSame($expected, MutedTermText::hasWords(MutedTermText::buildEntryWords($title, null), $needle));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function wordMatches(): iterable
    {
        yield 'punctuated term matches anywhere' => ['(g+)', '(g+) Neues Tablet', true];
        yield 'punctuated term inside a title' => ['(g+)', 'Golem (g+)-Artikel', true];
        yield 'punctuated term is case-folded' => ['(g+)', '(G+) x', true];
        yield 'punctuated term is literal' => ['(g+)', 'g Neues Tablet', false];
        yield 'word term matches the word' => ['Bayern', 'FC Bayern gewinnt', true];
        yield 'word term hits after a hyphen' => ['Bayern', 'FC-Bayern gewinnt', true];
        yield 'word term skips a longer word' => ['Bayern', 'Wetter in Oberbayern', false];
        yield 'word term skips a missing word' => ['Bayern', 'Wetter in Hamburg', false];
        yield 'word term finds the word after a longer one' => ['Bayern', 'Oberbayern und Bayern', true];
        yield 'case folds beyond ASCII' => ['über', 'Über alles', true];
        yield 'a decomposed title meets a composed term' => ['über', "U\u{308}ber alles", true];
        yield 'a composed title meets a decomposed term' => ["u\u{308}ber", 'Über alles', true];
        yield 'inner whitespace collapses' => ["Elon   Musk", 'Elon Musk sagt', true];
        yield 'digit edges are word edges' => ['5G', 'Netz 5G startet', true];
        yield 'empty term matches nothing' => ['', 'FC Bayern gewinnt', false];
        yield 'blank term matches nothing' => ['   ', 'FC Bayern gewinnt', false];
        yield 'phrase matches' => ['New in Symfony', 'New in Symfony 8.1: Better Enums', true];
        yield 'phrase is case-folded' => ['New in Symfony', 'new in symfony 8.1', true];
        yield 'phrase tolerates a double space in the title' => ['New in Symfony', 'New  in Symfony', true];
        yield 'phrase skips a longer first word' => ['New in Symfony', 'Renew in Symfony', false];
        yield 'phrase needs spaces, not hyphens' => ['New in Symfony', 'New-in-Symfony', false];
        yield 'a word start keeps its edge before trailing punctuation' => [
            'Anzeige:',
            'Nach PETA-Strafanzeige: Hamburger Feinkostkette zieht Konsequenzen',
            false,
        ];
        yield 'a term with trailing punctuation matches as a word start' => ['Anzeige:', 'Anzeige: Neues Auto', true];
        yield 'trailing punctuation leaves the end open' => ['Anzeige:', 'Anzeige:Neues Auto', true];
        yield 'a word end keeps its edge after leading punctuation' => ['#php', 'Neu in #phpstorm', false];
        yield 'leading punctuation leaves the start open' => ['#php', 'Neu in x#php', true];
        yield 'a term starting with a letter needs that word edge' => ['C++', 'Abc++ kompiliert', false];
        yield 'a term starting with a letter matches at a word edge' => ['C++', 'C++26 kommt', true];
        yield 'a leading star matches a prefix' => ['*coin', 'Bitcoin fällt', true];
        yield 'no star keeps the word edge' => ['coin', 'Bitcoin fällt', false];
        yield 'a trailing star matches a suffix' => ['trump*', 'Trumpism rises', true];
        yield 'a literal letter before a star keeps its edge' => ['trump*', 'Antitrumpism', false];
        yield 'a question mark is exactly one character' => ['colo?r', 'Colour me', true];
        yield 'a question mark is not optional' => ['colo?r', 'Color me', false];
        yield 'a star after punctuation matches the rest' => ['(5g+)*', '(5g+)Tablet', true];
        yield 'punctuation before a star stays literal' => ['(5g+)*', '5gg Tablet', false];
        yield 'a star between words matches a word' => ['elon * says', 'Elon Musk says', true];
        yield 'a star retries until the end edge holds' => ['a*z', 'a zz z', true];
        yield 'a star retries past a failing edge for good' => ['a*z', 'a zzy zy', false];
        yield 'a star between stars collapses' => ['a**z', 'abc z', true];
        yield 'a star spans spaces' => ['a*z', 'abc xyz', true];
        yield 'a slash and a backslash stay literal' => ['a/b\\c*', 'x a/b\\cd', true];
    }

    public function testSummaryHtmlIsReadAsText(): void
    {
        $words = MutedTermText::buildEntryWords('Title', '<p>Paid &amp; locked</p>');

        self::assertStringContainsString('paid & locked', $words);
    }

    public function testSummaryBlocksAreWordBoundaries(): void
    {
        $words = MutedTermText::buildEntryWords('Title', '<p>FC</p><p>Bayern</p>');

        self::assertTrue(MutedTermText::hasWords($words, 'bayern'));
    }

    public function testAPhraseSplitAcrossSummaryBlocksStillMatches(): void
    {
        $words = MutedTermText::buildEntryWords('Title', '<p>New in</p><p>Symfony 8.1</p>');

        self::assertTrue(MutedTermText::hasWords($words, 'new in symfony'));
    }

    public function testATermNeverSpansTheTitleAndTheSummary(): void
    {
        $words = MutedTermText::buildEntryWords('Elon', 'Musk spricht');

        self::assertFalse(MutedTermText::hasWords($words, 'elon musk'));
        self::assertTrue(MutedTermText::hasWords($words, 'musk'));
    }

    public function testAWildcardNeverSpansTheTitleAndTheSummary(): void
    {
        self::assertFalse(MutedTermText::hasWords(MutedTermText::buildEntryWords('Elon', 'says hello'), 'elon*says'));
        self::assertFalse(MutedTermText::hasWords(MutedTermText::buildEntryWords('Elon', 'says'), 'elon?says'));
    }

    public function testAWildcardTermOnALongSummaryAnswersCorrectly(): void
    {
        $needle = '*a*a*a*a*a*a*a*a*z';
        $summary = 'z ' . str_repeat('abcdefghij ', 1000);

        self::assertFalse(MutedTermText::hasWords(MutedTermText::buildEntryWords('title', $summary), $needle));
        self::assertTrue(MutedTermText::hasWords(MutedTermText::buildEntryWords('title', $summary . ' z'), $needle));
    }

    public function testAStarWhoseEndEdgeFailsLateStillFindsTheSummary(): void
    {
        $title = str_repeat('a ', 20000) . 'zqx';

        self::assertFalse(MutedTermText::hasWords(MutedTermText::buildEntryWords($title, 'a zqx'), 'a*zq'));
        self::assertTrue(MutedTermText::hasWords(MutedTermText::buildEntryWords($title, 'a zq'), 'a*zq'));
        self::assertTrue(MutedTermText::hasWords(MutedTermText::buildEntryWords('elon', 'elon says'), 'elon*says'));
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

    public function testHasWildcard(): void
    {
        self::assertTrue(MutedTermText::hasWildcard('a*'));
        self::assertTrue(MutedTermText::hasWildcard('colo?r'));
        self::assertFalse(MutedTermText::hasWildcard('fc bayern'));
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

    public function testTheEntryWordsStartWithTheEntryTitle(): void
    {
        self::assertStringStartsWith(
            MutedTermText::buildEntryTitle('Weekly  Roundup') . "\u{1F}",
            MutedTermText::buildEntryWords('Weekly  Roundup', 'Summary'),
        );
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
