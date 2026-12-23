<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute\Model;

use App\Entity\MutedTerm;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Model\MutedEntryTextModel;
use App\Service\Library\Mute\Model\MutedTermModel;
use App\Service\Library\Mute\Support\MutedTermText;
use App\Service\Social\AuthorHandle\Model\AuthorHandleModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MutedTermModelTest extends TestCase
{
    public function testABareAccountMatchesTheNameOnAnyInstance(): void
    {
        $term = $this->account('alice');

        $mastodon = new AuthorHandleModel('alice@a.social', 'alice');
        $bluesky = new AuthorHandleModel('alice.bsky.social', 'alice');
        $other = new AuthorHandleModel('alicesmith.bsky.social', 'alicesmith');

        self::assertTrue($term->isMatchedBy($this->entry($mastodon)));
        self::assertTrue($term->isMatchedBy($this->entry($bluesky)));
        self::assertFalse($term->isMatchedBy($this->entry($other)));
    }

    public function testAQualifiedAccountMatchesExactly(): void
    {
        $mastodon = $this->account('alice@a.social');
        $bluesky = $this->account('alice.bsky.social');

        self::assertTrue($mastodon->isMatchedBy($this->entry(new AuthorHandleModel('alice@a.social', 'alice'))));
        self::assertFalse($mastodon->isMatchedBy($this->entry(new AuthorHandleModel('alice@b.social', 'alice'))));
        self::assertFalse($bluesky->isMatchedBy($this->entry(new AuthorHandleModel('alice.example.com', 'alice'))));
    }

    public function testADottedAccountWithoutInstanceIsAFullHandle(): void
    {
        $term = $this->account('alice.bsky.social');

        self::assertTrue($term->isMatchedBy($this->entry(new AuthorHandleModel('alice.bsky.social', 'alice'))));
        self::assertFalse($term->isMatchedBy($this->entry(new AuthorHandleModel('alice.bsky.social@a.social', 'x'))));
    }

    public function testAnAccountTermNeverMatchesAnEntryWithoutHandle(): void
    {
        self::assertFalse($this->account('alice')->isMatchedBy($this->entry(null)));
    }

    public function testABlankAccountTermMatchesNothing(): void
    {
        $handle = new AuthorHandleModel('alice@a.social', 'alice');

        self::assertFalse($this->account('')->isMatchedBy($this->entry($handle)));
    }

    public function testAWordsTermIgnoresTheHandle(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Words, 'alice', null);

        self::assertFalse($term->isMatchedBy($this->entry(new AuthorHandleModel('alice@a.social', 'alice'))));
    }

    public function testAWordsTermNeedsAWordEdgeAtEachEndThatIsALetter(): void
    {
        $word = new MutedTermModel(1, 1, MutedTermKind::Words, 'bayern', null);
        $punctuated = new MutedTermModel(1, 1, MutedTermKind::Words, '(g+)', null);
        $wordStart = new MutedTermModel(1, 1, MutedTermKind::Words, 'anzeige:', null);

        self::assertFalse($word->isMatchedBy(new MutedEntryTextModel(1, 'wetter in oberbayern', '', null, [])));
        self::assertTrue($word->isMatchedBy(new MutedEntryTextModel(1, 'oberbayern und bayern', '', null, [])));
        self::assertTrue($punctuated->isMatchedBy(new MutedEntryTextModel(1, 'golem(g+)-artikel', '', null, [])));
        $petaText = new MutedEntryTextModel(1, 'peta-strafanzeige: hamburg', '', null, []);
        self::assertFalse($wordStart->isMatchedBy($petaText));
        self::assertTrue($wordStart->isMatchedBy(new MutedEntryTextModel(1, 'anzeige: neues auto', '', null, [])));
    }

    #[DataProvider('wordMatches')]
    public function testAWordsTermFollowsTheWholeWordRule(string $term, string $title, bool $expected): void
    {
        $model = new MutedTermModel(1, 1, MutedTermKind::Words, MutedTermText::normalizeWords($term), null);

        self::assertSame($expected, $model->isMatchedBy($this->entryText($title, null)));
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

    public function testSummaryBlocksAreWordBoundaries(): void
    {
        self::assertTrue($this->words('bayern')->isMatchedBy($this->entryText('Title', '<p>FC</p><p>Bayern</p>')));
    }

    public function testAPhraseSplitAcrossSummaryBlocksStillMatches(): void
    {
        $text = $this->entryText('Title', '<p>New in</p><p>Symfony 8.1</p>');

        self::assertTrue($this->words('new in symfony')->isMatchedBy($text));
    }

    public function testATermNeverSpansTheTitleAndTheSummary(): void
    {
        $text = $this->entryText('Elon', 'Musk spricht');

        self::assertFalse($this->words('elon musk')->isMatchedBy($text));
        self::assertTrue($this->words('musk')->isMatchedBy($text));
    }

    public function testAWildcardNeverSpansTheTitleAndTheSummary(): void
    {
        self::assertFalse($this->words('elon*says')->isMatchedBy($this->entryText('Elon', 'says hello')));
        self::assertFalse($this->words('elon?says')->isMatchedBy($this->entryText('Elon', 'says')));
    }

    public function testAWildcardTermOnALongSummaryAnswersCorrectly(): void
    {
        $term = $this->words('*a*a*a*a*a*a*a*a*z');
        $summary = 'z ' . str_repeat('abcdefghij ', 1000);

        self::assertFalse($term->isMatchedBy($this->entryText('title', $summary)));
        self::assertTrue($term->isMatchedBy($this->entryText('title', $summary . ' z')));
    }

    public function testAStarWhoseEndEdgeFailsLateStillFindsTheSummary(): void
    {
        $term = $this->words('a*zq');
        $title = str_repeat('a ', 20000) . 'zqx';

        self::assertFalse($term->isMatchedBy($this->entryText($title, 'a zqx')));
        self::assertTrue($term->isMatchedBy($this->entryText($title, 'a zq')));
    }

    public function testAWordsStarFailingInTheTitleStillMatchesTheSummary(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Words, 'elon*says', null);

        self::assertTrue($term->isMatchedBy($this->titled('elon', 'elon says')));
        self::assertFalse($term->isMatchedBy($this->titled('elon', 'elon')));
    }

    public function testAStoredVagueWordsTermMatchesItsWildcardsLiterally(): void
    {
        $star = new MutedTermModel(1, 1, MutedTermKind::Words, '*', null);
        $marks = new MutedTermModel(1, 1, MutedTermKind::Words, '?!', null);
        $letter = new MutedTermModel(1, 1, MutedTermKind::Words, 'a*', null);

        self::assertTrue($star->isMatchedBy($this->titled('rated 5 *', 'x')));
        self::assertFalse($star->isMatchedBy($this->titled('anything at all', 'x')));
        self::assertTrue($marks->isMatchedBy($this->titled('really?!', 'x')));
        self::assertFalse($marks->isMatchedBy($this->titled('really?', 'x!')));
        self::assertTrue($letter->isMatchedBy($this->titled('plan a* wins', 'x')));
        self::assertFalse($letter->isMatchedBy($this->titled('plan ab wins', 'x')));
        self::assertFalse($letter->isMatchedBy($this->titled('plan ba* wins', 'x')));
    }

    public function testAStoredVagueTitleTermMatchesOnlyItsLiteralTitle(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, '?', null);

        self::assertTrue($term->isMatchedBy($this->titled('?', 'x')));
        self::assertFalse($term->isMatchedBy($this->titled('a', 'x')));
        self::assertFalse($term->isMatchedBy($this->titled('??', 'x')));
    }

    public function testATitleTermMatchesAnEntryWhoseWholeTitleIsTheTerm(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'weekly roundup', null);

        self::assertTrue($term->isMatchedBy($this->titled('weekly roundup', 'something else')));
    }

    public function testATitleTermPassesOverATitleThatOnlyContainsIt(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'weekly roundup', null);

        self::assertFalse($term->isMatchedBy($this->titled('the weekly roundup', 'x')));
        self::assertFalse($term->isMatchedBy($this->titled('weekly roundup #12', 'x')));
    }

    public function testATitleTermWithAWildcardMatchesThePrefixedTitles(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'breaking: *', null);

        self::assertTrue($term->isMatchedBy($this->titled('breaking: storm', 'x')));
        self::assertFalse($term->isMatchedBy($this->titled('not breaking: storm', 'x')));
    }

    public function testATitleTermEndingInAQuestionMarkStillMatchesItsOwnTitle(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'is this the end?', null);

        self::assertTrue($term->isMatchedBy($this->titled('is this the end?', 'x')));
        self::assertTrue($term->isMatchedBy($this->titled('is this the end!', 'x')));
        self::assertFalse($term->isMatchedBy($this->titled('is this the end', 'x')));
    }

    public function testATitleWildcardNeverReadsTheSummary(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'a*z', null);

        self::assertFalse($term->isMatchedBy($this->titled('a', 'z')));
    }

    public function testATitleTermIgnoresASummaryThatEqualsIt(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'weekly roundup', null);

        self::assertFalse($term->isMatchedBy($this->titled('monday', 'weekly roundup')));
    }

    public function testATitleTermIgnoresTheHandle(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'alice', null);

        self::assertFalse($term->isMatchedBy($this->entry(new AuthorHandleModel('alice@a.social', 'alice'))));
    }

    public function testFindPrefilterFragment(): void
    {
        $words = new MutedTermModel(1, 1, MutedTermKind::Words, 'überwachung', null);

        self::assertSame('berwachung', $words->findPrefilterFragment());
        self::assertSame('coin', (new MutedTermModel(1, 1, MutedTermKind::Words, '*coin', null))
            ->findPrefilterFragment());
        self::assertSame('alice', $this->account('alice@a.social')->findPrefilterFragment());
        self::assertSame('alice', $this->account('alice')->findPrefilterFragment());
        self::assertSame('roundup', (new MutedTermModel(1, 1, MutedTermKind::Title, 'weekly roundup', null))
            ->findPrefilterFragment());
    }

    private function account(string $needle): MutedTermModel
    {
        return new MutedTermModel(1, 1, MutedTermKind::Account, $needle, null);
    }

    public function testACategoryTermMatchesAWholeLabel(): void
    {
        self::assertTrue($this->category('sponsored')->isMatchedBy($this->labelled(['sponsored'])));
    }

    public function testACategoryTermMatchesAnyOfTheLabels(): void
    {
        $text = $this->labelled(['politics', 'sponsored']);

        self::assertTrue($this->category('sponsored')->isMatchedBy($text));
    }

    public function testACategoryTermLeavesALabelThatOnlyContainsIt(): void
    {
        self::assertFalse($this->category('sport')->isMatchedBy($this->labelled(['motorsport', 'sport news'])));
    }

    public function testACategoryWildcardMatchesLabels(): void
    {
        self::assertTrue($this->category('sponsor*')->isMatchedBy($this->labelled(['sponsored content'])));
        self::assertTrue($this->category('?ews')->isMatchedBy($this->labelled(['news'])));
    }

    public function testACategoryTermLeavesAnEntryWithoutCategories(): void
    {
        self::assertFalse($this->category('sponsored')->isMatchedBy($this->labelled([])));
    }

    public function testATitleTermNeverReadsCategories(): void
    {
        $title = new MutedTermModel(1, 1, MutedTermKind::Title, 'sponsored', null);

        self::assertFalse($title->isMatchedBy(new MutedEntryTextModel(1, 'other', '', null, ['sponsored'])));
    }

    public function testACategoryTermNeverReadsTheTitle(): void
    {
        $text = new MutedEntryTextModel(1, 'weekly roundup', '', null, []);

        self::assertFalse($this->category('weekly roundup')->isMatchedBy($text));
    }

    public function testACategoryTermPrefiltersOnItsLongestRun(): void
    {
        self::assertSame('sponsor', $this->category('sponsor*')->findPrefilterFragment());
    }

    private function category(string $needle): MutedTermModel
    {
        return new MutedTermModel(1, 1, MutedTermKind::Category, $needle, null);
    }

    /** @param list<string> $categories */
    private function labelled(array $categories): MutedEntryTextModel
    {
        return new MutedEntryTextModel(1, '', '', null, $categories);
    }

    private function words(string $needle): MutedTermModel
    {
        return new MutedTermModel(1, 1, MutedTermKind::Words, $needle, null);
    }

    private function entry(?AuthorHandleModel $handle): MutedEntryTextModel
    {
        return new MutedEntryTextModel(1, 'some title', '', $handle, []);
    }

    private function titled(string $title, string $summary): MutedEntryTextModel
    {
        return new MutedEntryTextModel(1, $title, $summary, null, []);
    }

    private function entryText(string $title, ?string $summary): MutedEntryTextModel
    {
        return new MutedEntryTextModel(
            1,
            MutedTermText::buildEntryTitle($title),
            MutedTermText::buildEntrySummary($summary),
            null,
            [],
        );
    }

    public function testFromTermCarriesTheNormalisedNeedleAndTheOwner(): void
    {
        $at = new \DateTimeImmutable('2026-11-29 10:00:00');
        $user = new User('model@example.com', $at);
        $term = new MutedTerm($user, MutedTermKind::Words, 'FC Bayern', 'fc bayern', $at);
        (new \ReflectionProperty($term, 'id'))->setValue($term, 7);
        (new \ReflectionProperty($user, 'id'))->setValue($user, 3);

        $model = MutedTermModel::fromTerm($term, [5]);

        self::assertEquals(new MutedTermModel(7, 3, MutedTermKind::Words, 'fc bayern', [5]), $model);
    }

    public function testATermWithNoFeedLeftIsForNoFeed(): void
    {
        $onAllFeeds = new MutedTermModel(1, 1, MutedTermKind::Words, 'bayern', null);
        $onOneFeed = new MutedTermModel(1, 1, MutedTermKind::Words, 'bayern', [3]);
        $onNoFeed = new MutedTermModel(1, 1, MutedTermKind::Words, 'bayern', []);

        self::assertTrue($onAllFeeds->isForFeed(3));
        self::assertTrue($onOneFeed->isForFeed(3));
        self::assertFalse($onNoFeed->isForFeed(3));
        self::assertTrue($onAllFeeds->isForFeed(4));
        self::assertFalse($onOneFeed->isForFeed(4));
        self::assertFalse($onNoFeed->isForFeed(4));
    }
}
