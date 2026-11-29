<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute\Model;

use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Model\AuthorHandleModel;
use App\Service\Library\Mute\Model\MutedEntryTextModel;
use App\Service\Library\Mute\Model\MutedTermModel;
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

    public function testFindPrefilterFragment(): void
    {
        $words = new MutedTermModel(1, 1, MutedTermKind::Words, 'überwachung');

        self::assertSame('berwachung', $words->findPrefilterFragment());
        self::assertSame('alice', $this->account('alice@a.social')->findPrefilterFragment());
        self::assertSame('alice', $this->account('alice')->findPrefilterFragment());
    }

    private function account(string $needle): MutedTermModel
    {
        return new MutedTermModel(1, 1, MutedTermKind::Account, $needle);
    }

    private function entry(?AuthorHandleModel $handle): MutedEntryTextModel
    {
        return new MutedEntryTextModel(1, 1, 'some title', $handle);
    }
}
