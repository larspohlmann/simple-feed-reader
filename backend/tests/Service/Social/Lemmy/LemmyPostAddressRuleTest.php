<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Lemmy;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\Feed;
use App\Enum\SocialNetwork;
use App\Service\Social\Lemmy\LemmyPostAddressRule;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Service\Social\Social\Model\SocialPostAddressModel;
use App\Tests\Support\LemmyPostEntries;
use App\Tests\Support\SocialAccounts;
use PHPUnit\Framework\TestCase;

final class LemmyPostAddressRuleTest extends TestCase
{
    public function testTheAuthorIsTheEntryAuthorsLemmyHandle(): void
    {
        $entry = self::authoredEntry('https://lemmy.example/u/Alice');

        self::assertSame(
            'alice@lemmy.example',
            new LemmyPostAddressRule()->findAuthorIdentity($entry, self::post(LemmyPostEntries::PAGE)),
        );
    }

    public function testAnAuthorWithoutALemmyProfileHasNoIdentity(): void
    {
        $entry = self::authoredEntry(null);

        self::assertNull(new LemmyPostAddressRule()->findAuthorIdentity($entry, self::post(LemmyPostEntries::PAGE)));
    }

    public function testTheOwnPostIdIsThePostsAddress(): void
    {
        $account = SocialAccounts::lemmyOf(SocialAccounts::owner());

        self::assertSame(
            'https://other.example/post/7',
            new LemmyPostAddressRule()->requireOwnPostId(self::post('https://other.example/post/7'), $account),
        );
    }

    public function testAnAddressThatIsNoLemmyPostIsRefused(): void
    {
        $account = SocialAccounts::lemmyOf(SocialAccounts::owner());

        $this->expectException(SocialPostRefusedException::class);

        new LemmyPostAddressRule()->requireOwnPostId(self::post('https://other.example/c/news'), $account);
    }

    public function testALemmyReplyUrlIsRefused(): void
    {
        $this->expectException(SocialPostRefusedException::class);
        $this->expectExceptionMessage('A Lemmy post has no thread replies to delete.');

        new LemmyPostAddressRule()->requireOwnReplyId(
            'https://lemmy.example/comment/5',
            SocialAccounts::lemmyOf(SocialAccounts::owner()),
        );
    }

    public function testALemmyReplyIsRefused(): void
    {
        $this->expectException(SocialPostRefusedException::class);
        $this->expectExceptionMessage('A Lemmy post has no thread replies to delete.');

        new LemmyPostAddressRule()->requireOwnReplyGuids(
            'https://lemmy.example/comment/5',
            SocialAccounts::lemmyOf(SocialAccounts::owner()),
        );
    }

    public function testACommentAddressIsAReply(): void
    {
        self::assertEquals(
            self::post('https://lemmy.example/comment/34'),
            new LemmyPostAddressRule()->parseReply('https://lemmy.example/comment/34'),
        );
    }

    public function testAPostPageIsNoReply(): void
    {
        self::assertNull(new LemmyPostAddressRule()->parseReply('https://lemmy.example/post/12'));
    }

    private static function post(string $address): SocialPostAddressModel
    {
        return new SocialPostAddressModel(SocialNetwork::Lemmy, $address);
    }

    private static function authoredEntry(?string $profileUrl): Entry
    {
        $entry = LemmyPostEntries::buildEntry(new Feed('https://lemmy.example/feeds/c/news.xml'));
        $entry->setAuthor(new EntryAuthor('Alice', $profileUrl));

        return $entry;
    }
}
