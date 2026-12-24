<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule\Model;

use App\Entity\Rule;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Service\Library\Rule\Model\EntryTextModel;
use App\Service\Library\Rule\Model\RuleModel;
use App\Service\Library\Rule\Support\RuleText;
use App\Service\Social\AuthorHandle\Model\AuthorHandleModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RuleModelTest extends TestCase
{
    public function testABareAccountMatchesTheNameOnAnyInstance(): void
    {
        $rule = $this->account('alice');

        $mastodon = new AuthorHandleModel('alice@a.social', 'alice');
        $bluesky = new AuthorHandleModel('alice.bsky.social', 'alice');
        $other = new AuthorHandleModel('alicesmith.bsky.social', 'alicesmith');

        self::assertTrue($rule->isMatchedBy($this->entry($mastodon)));
        self::assertTrue($rule->isMatchedBy($this->entry($bluesky)));
        self::assertFalse($rule->isMatchedBy($this->entry($other)));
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
        $rule = $this->account('alice.bsky.social');

        self::assertTrue($rule->isMatchedBy($this->entry(new AuthorHandleModel('alice.bsky.social', 'alice'))));
        self::assertFalse($rule->isMatchedBy($this->entry(new AuthorHandleModel('alice.bsky.social@a.social', 'x'))));
    }

    public function testAnAccountRuleNeverMatchesAnEntryWithoutHandle(): void
    {
        self::assertFalse($this->account('alice')->isMatchedBy($this->entry(null)));
    }

    public function testABlankAccountRuleMatchesNothing(): void
    {
        $handle = new AuthorHandleModel('alice@a.social', 'alice');

        self::assertFalse($this->account('')->isMatchedBy($this->entry($handle)));
    }

    public function testOnlyRulesOfOneUserShareAnOutcome(): void
    {
        $rule = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, 'alice', null);
        $sameUser = new RuleModel(2, 1, RuleAction::Mute, RuleConditionKind::Title, 'bob', [3]);
        $otherUser = new RuleModel(3, 2, RuleAction::Mute, RuleConditionKind::Words, 'alice', null);

        self::assertSame($rule->buildOutcomeKey(), $sameUser->buildOutcomeKey());
        self::assertNotSame($rule->buildOutcomeKey(), $otherUser->buildOutcomeKey());
    }

    public function testAWordsRuleIgnoresTheHandle(): void
    {
        $rule = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, 'alice', null);

        self::assertFalse($rule->isMatchedBy($this->entry(new AuthorHandleModel('alice@a.social', 'alice'))));
    }

    public function testAWordsRuleNeedsAWordEdgeAtEachEndThatIsALetter(): void
    {
        $word = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, 'bayern', null);
        $punctuated = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, '(g+)', null);
        $wordStart = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, 'anzeige:', null);

        self::assertFalse($word->isMatchedBy(new EntryTextModel(1, 'wetter in oberbayern', '', null, [])));
        self::assertTrue($word->isMatchedBy(new EntryTextModel(1, 'oberbayern und bayern', '', null, [])));
        self::assertTrue($punctuated->isMatchedBy(new EntryTextModel(1, 'golem(g+)-artikel', '', null, [])));
        $petaText = new EntryTextModel(1, 'peta-strafanzeige: hamburg', '', null, []);
        self::assertFalse($wordStart->isMatchedBy($petaText));
        self::assertTrue($wordStart->isMatchedBy(new EntryTextModel(1, 'anzeige: neues auto', '', null, [])));
    }

    #[DataProvider('wordMatches')]
    public function testAWordsTermFollowsTheWholeWordRule(string $term, string $title, bool $expected): void
    {
        $model = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, RuleText::normalizeWords($term), null);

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

    public function testARuleNeverSpansTheTitleAndTheSummary(): void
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

    public function testAWildcardRuleOnALongSummaryAnswersCorrectly(): void
    {
        $rule = $this->words('*a*a*a*a*a*a*a*a*z');
        $summary = 'z ' . str_repeat('abcdefghij ', 1000);

        self::assertFalse($rule->isMatchedBy($this->entryText('title', $summary)));
        self::assertTrue($rule->isMatchedBy($this->entryText('title', $summary . ' z')));
    }

    public function testAStarWhoseEndEdgeFailsLateStillFindsTheSummary(): void
    {
        $rule = $this->words('a*zq');
        $title = str_repeat('a ', 20000) . 'zqx';

        self::assertFalse($rule->isMatchedBy($this->entryText($title, 'a zqx')));
        self::assertTrue($rule->isMatchedBy($this->entryText($title, 'a zq')));
    }

    public function testAWordsStarFailingInTheTitleStillMatchesTheSummary(): void
    {
        $rule = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, 'elon*says', null);

        self::assertTrue($rule->isMatchedBy($this->titled('elon', 'elon says')));
        self::assertFalse($rule->isMatchedBy($this->titled('elon', 'elon')));
    }

    public function testAStoredVagueWordsRuleMatchesItsWildcardsLiterally(): void
    {
        $star = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, '*', null);
        $marks = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, '?!', null);
        $letter = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, 'a*', null);

        self::assertTrue($star->isMatchedBy($this->titled('rated 5 *', 'x')));
        self::assertFalse($star->isMatchedBy($this->titled('anything at all', 'x')));
        self::assertTrue($marks->isMatchedBy($this->titled('really?!', 'x')));
        self::assertFalse($marks->isMatchedBy($this->titled('really?', 'x!')));
        self::assertTrue($letter->isMatchedBy($this->titled('plan a* wins', 'x')));
        self::assertFalse($letter->isMatchedBy($this->titled('plan ab wins', 'x')));
        self::assertFalse($letter->isMatchedBy($this->titled('plan ba* wins', 'x')));
    }

    public function testAStoredVagueTitleRuleMatchesOnlyItsLiteralTitle(): void
    {
        $rule = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Title, '?', null);

        self::assertTrue($rule->isMatchedBy($this->titled('?', 'x')));
        self::assertFalse($rule->isMatchedBy($this->titled('a', 'x')));
        self::assertFalse($rule->isMatchedBy($this->titled('??', 'x')));
    }

    public function testATitleRuleMatchesAnEntryWhoseWholeTitleIsTheTerm(): void
    {
        $rule = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Title, 'weekly roundup', null);

        self::assertTrue($rule->isMatchedBy($this->titled('weekly roundup', 'something else')));
    }

    public function testATitleRulePassesOverATitleThatOnlyContainsIt(): void
    {
        $rule = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Title, 'weekly roundup', null);

        self::assertFalse($rule->isMatchedBy($this->titled('the weekly roundup', 'x')));
        self::assertFalse($rule->isMatchedBy($this->titled('weekly roundup #12', 'x')));
    }

    public function testATitleRuleWithAWildcardMatchesThePrefixedTitles(): void
    {
        $rule = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Title, 'breaking: *', null);

        self::assertTrue($rule->isMatchedBy($this->titled('breaking: storm', 'x')));
        self::assertFalse($rule->isMatchedBy($this->titled('not breaking: storm', 'x')));
    }

    public function testATitleRuleEndingInAQuestionMarkStillMatchesItsOwnTitle(): void
    {
        $rule = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Title, 'is this the end?', null);

        self::assertTrue($rule->isMatchedBy($this->titled('is this the end?', 'x')));
        self::assertTrue($rule->isMatchedBy($this->titled('is this the end!', 'x')));
        self::assertFalse($rule->isMatchedBy($this->titled('is this the end', 'x')));
    }

    public function testATitleWildcardNeverReadsTheSummary(): void
    {
        $rule = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Title, 'a*z', null);

        self::assertFalse($rule->isMatchedBy($this->titled('a', 'z')));
    }

    public function testATitleRuleIgnoresASummaryThatEqualsIt(): void
    {
        $rule = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Title, 'weekly roundup', null);

        self::assertFalse($rule->isMatchedBy($this->titled('monday', 'weekly roundup')));
    }

    public function testATitleRuleIgnoresTheHandle(): void
    {
        $rule = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Title, 'alice', null);

        self::assertFalse($rule->isMatchedBy($this->entry(new AuthorHandleModel('alice@a.social', 'alice'))));
    }

    public function testFindPrefilterFragment(): void
    {
        $words = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, 'überwachung', null);

        self::assertSame('berwachung', $words->findPrefilterFragment());
        self::assertSame('coin', (new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, '*coin', null))
            ->findPrefilterFragment());
        self::assertSame('alice', $this->account('alice@a.social')->findPrefilterFragment());
        self::assertSame('alice', $this->account('alice')->findPrefilterFragment());
        $title = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Title, 'weekly roundup', null);
        self::assertSame('roundup', $title->findPrefilterFragment());
    }

    private function account(string $needle): RuleModel
    {
        return new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Account, $needle, null);
    }

    public function testACategoryRuleMatchesAWholeLabel(): void
    {
        self::assertTrue($this->category('sponsored')->isMatchedBy($this->labelled(['sponsored'])));
    }

    public function testACategoryRuleMatchesAnyOfTheLabels(): void
    {
        $text = $this->labelled(['politics', 'sponsored']);

        self::assertTrue($this->category('sponsored')->isMatchedBy($text));
    }

    public function testACategoryRuleLeavesALabelThatOnlyContainsIt(): void
    {
        self::assertFalse($this->category('sport')->isMatchedBy($this->labelled(['motorsport', 'sport news'])));
    }

    public function testACategoryWildcardMatchesLabels(): void
    {
        self::assertTrue($this->category('sponsor*')->isMatchedBy($this->labelled(['sponsored content'])));
        self::assertTrue($this->category('?ews')->isMatchedBy($this->labelled(['news'])));
    }

    public function testACategoryRuleLeavesAnEntryWithoutCategories(): void
    {
        self::assertFalse($this->category('sponsored')->isMatchedBy($this->labelled([])));
    }

    public function testATitleRuleNeverReadsCategories(): void
    {
        $title = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Title, 'sponsored', null);

        self::assertFalse($title->isMatchedBy(new EntryTextModel(1, 'other', '', null, ['sponsored'])));
    }

    public function testACategoryRuleNeverReadsTheTitle(): void
    {
        $text = new EntryTextModel(1, 'weekly roundup', '', null, []);

        self::assertFalse($this->category('weekly roundup')->isMatchedBy($text));
    }

    public function testACategoryRulePrefiltersOnItsLongestRun(): void
    {
        self::assertSame('sponsor', $this->category('sponsor*')->findPrefilterFragment());
    }

    private function category(string $needle): RuleModel
    {
        return new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Category, $needle, null);
    }

    /** @param list<string> $categories */
    private function labelled(array $categories): EntryTextModel
    {
        return new EntryTextModel(1, '', '', null, $categories);
    }

    private function words(string $needle): RuleModel
    {
        return new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, $needle, null);
    }

    private function entry(?AuthorHandleModel $handle): EntryTextModel
    {
        return new EntryTextModel(1, 'some title', '', $handle, []);
    }

    private function titled(string $title, string $summary): EntryTextModel
    {
        return new EntryTextModel(1, $title, $summary, null, []);
    }

    private function entryText(string $title, ?string $summary): EntryTextModel
    {
        return new EntryTextModel(
            1,
            RuleText::buildEntryTitle($title),
            RuleText::buildEntrySummary($summary),
            null,
            [],
        );
    }

    public function testFromRuleCarriesTheNormalisedNeedleAndTheOwner(): void
    {
        $at = new \DateTimeImmutable('2026-11-29 10:00:00');
        $user = new User('model@example.com', $at);
        $rule = new Rule($user, RuleAction::Mute, RuleConditionKind::Words, 'FC Bayern', 'fc bayern', $at);
        (new \ReflectionProperty($rule, 'id'))->setValue($rule, 7);
        (new \ReflectionProperty($user, 'id'))->setValue($user, 3);

        $model = RuleModel::fromRule($rule, [5]);

        self::assertEquals(new RuleModel(7, 3, RuleAction::Mute, RuleConditionKind::Words, 'fc bayern', [5]), $model);
    }

    public function testARuleWithNoFeedLeftIsForNoFeed(): void
    {
        $onAllFeeds = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, 'bayern', null);
        $onOneFeed = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, 'bayern', [3]);
        $onNoFeed = new RuleModel(1, 1, RuleAction::Mute, RuleConditionKind::Words, 'bayern', []);

        self::assertTrue($onAllFeeds->isForFeed(3));
        self::assertTrue($onOneFeed->isForFeed(3));
        self::assertFalse($onNoFeed->isForFeed(3));
        self::assertTrue($onAllFeeds->isForFeed(4));
        self::assertFalse($onOneFeed->isForFeed(4));
        self::assertFalse($onNoFeed->isForFeed(4));
    }
}
