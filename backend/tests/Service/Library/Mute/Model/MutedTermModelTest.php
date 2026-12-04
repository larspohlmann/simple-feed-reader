<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute\Model;

use App\Entity\MutedTerm;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Model\MutedEntryTextModel;
use App\Service\Library\Mute\Model\MutedTermModel;
use App\Service\Social\AuthorHandle\Model\AuthorHandleModel;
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
        $term = new MutedTermModel(1, 1, MutedTermKind::Words, 'alice');

        self::assertFalse($term->isMatchedBy($this->entry(new AuthorHandleModel('alice@a.social', 'alice'))));
    }

    public function testAWordsTermNeedsAWordEdgeAtEachEndThatIsALetter(): void
    {
        $word = new MutedTermModel(1, 1, MutedTermKind::Words, 'bayern');
        $punctuated = new MutedTermModel(1, 1, MutedTermKind::Words, '(g+)');
        $wordStart = new MutedTermModel(1, 1, MutedTermKind::Words, 'anzeige:');

        self::assertFalse($word->isMatchedBy(new MutedEntryTextModel(1, 'wetter in oberbayern', '', null)));
        self::assertTrue($word->isMatchedBy(new MutedEntryTextModel(1, 'oberbayern und bayern', '', null)));
        self::assertTrue($punctuated->isMatchedBy(new MutedEntryTextModel(1, 'golem(g+)-artikel', '', null)));
        self::assertFalse($wordStart->isMatchedBy(new MutedEntryTextModel(1, 'peta-strafanzeige: hamburg', '', null)));
        self::assertTrue($wordStart->isMatchedBy(new MutedEntryTextModel(1, 'anzeige: neues auto', '', null)));
    }

    public function testAWordsStarFailingInTheTitleStillMatchesTheSummary(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Words, 'elon*says');

        self::assertTrue($term->isMatchedBy($this->titled('elon', 'elon says')));
        self::assertFalse($term->isMatchedBy($this->titled('elon', 'elon')));
    }

    public function testAStoredVagueWordsTermMatchesItsWildcardsLiterally(): void
    {
        $star = new MutedTermModel(1, 1, MutedTermKind::Words, '*');
        $marks = new MutedTermModel(1, 1, MutedTermKind::Words, '?!');
        $letter = new MutedTermModel(1, 1, MutedTermKind::Words, 'a*');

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
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, '?');

        self::assertTrue($term->isMatchedBy($this->titled('?', 'x')));
        self::assertFalse($term->isMatchedBy($this->titled('a', 'x')));
        self::assertFalse($term->isMatchedBy($this->titled('??', 'x')));
    }

    public function testATitleTermMatchesAnEntryWhoseWholeTitleIsTheTerm(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'weekly roundup');

        self::assertTrue($term->isMatchedBy($this->titled('weekly roundup', 'something else')));
    }

    public function testATitleTermPassesOverATitleThatOnlyContainsIt(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'weekly roundup');

        self::assertFalse($term->isMatchedBy($this->titled('the weekly roundup', 'x')));
        self::assertFalse($term->isMatchedBy($this->titled('weekly roundup #12', 'x')));
    }

    public function testATitleTermWithAWildcardMatchesThePrefixedTitles(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'breaking: *');

        self::assertTrue($term->isMatchedBy($this->titled('breaking: storm', 'x')));
        self::assertFalse($term->isMatchedBy($this->titled('not breaking: storm', 'x')));
    }

    public function testATitleTermEndingInAQuestionMarkStillMatchesItsOwnTitle(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'is this the end?');

        self::assertTrue($term->isMatchedBy($this->titled('is this the end?', 'x')));
        self::assertTrue($term->isMatchedBy($this->titled('is this the end!', 'x')));
        self::assertFalse($term->isMatchedBy($this->titled('is this the end', 'x')));
    }

    public function testATitleWildcardNeverReadsTheSummary(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'a*z');

        self::assertFalse($term->isMatchedBy($this->titled('a', 'z')));
    }

    public function testATitleTermIgnoresASummaryThatEqualsIt(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'weekly roundup');

        self::assertFalse($term->isMatchedBy($this->titled('monday', 'weekly roundup')));
    }

    public function testATitleTermIgnoresTheHandle(): void
    {
        $term = new MutedTermModel(1, 1, MutedTermKind::Title, 'alice');

        self::assertFalse($term->isMatchedBy($this->entry(new AuthorHandleModel('alice@a.social', 'alice'))));
    }

    public function testFindPrefilterFragment(): void
    {
        $words = new MutedTermModel(1, 1, MutedTermKind::Words, 'überwachung');

        self::assertSame('berwachung', $words->findPrefilterFragment());
        self::assertSame('coin', (new MutedTermModel(1, 1, MutedTermKind::Words, '*coin'))->findPrefilterFragment());
        self::assertSame('alice', $this->account('alice@a.social')->findPrefilterFragment());
        self::assertSame('alice', $this->account('alice')->findPrefilterFragment());
        self::assertSame('roundup', (new MutedTermModel(1, 1, MutedTermKind::Title, 'weekly roundup'))
            ->findPrefilterFragment());
    }

    private function account(string $needle): MutedTermModel
    {
        return new MutedTermModel(1, 1, MutedTermKind::Account, $needle);
    }

    private function entry(?AuthorHandleModel $handle): MutedEntryTextModel
    {
        return new MutedEntryTextModel(1, 'some title', 'some title', $handle);
    }

    private function titled(string $title, string $summary): MutedEntryTextModel
    {
        return new MutedEntryTextModel(1, $title . "\u{1F}" . $summary, $title, null);
    }

    public function testFromTermCarriesTheNormalisedNeedleAndTheOwner(): void
    {
        $at = new \DateTimeImmutable('2026-11-29 10:00:00');
        $user = new User('model@example.com', $at);
        $term = new MutedTerm($user, MutedTermKind::Words, 'FC Bayern', 'fc bayern', $at);
        (new \ReflectionProperty($term, 'id'))->setValue($term, 7);
        (new \ReflectionProperty($user, 'id'))->setValue($user, 3);

        $model = MutedTermModel::fromTerm($term);

        self::assertEquals(new MutedTermModel(7, 3, MutedTermKind::Words, 'fc bayern'), $model);
    }
}
