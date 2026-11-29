<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute\Support;

use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;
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
}
