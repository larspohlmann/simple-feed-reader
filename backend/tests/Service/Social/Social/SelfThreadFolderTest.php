<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Social;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\EntryMedium;
use App\Entity\Feed;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Enum\ShareKind;
use App\Service\Content\Comments\Model\CommentAuthorModel;
use App\Service\Content\Comments\Model\CommentEmbedsModel;
use App\Service\Content\Comments\Model\EntryCommentModel;
use App\Service\Social\Social\Model\SelfReplyChainModel;
use App\Service\Social\Social\SelfThreadFolder;
use App\Tests\DbTestCase;
use App\Tests\Support\EntryUrlHashes;
use App\Tests\Support\SelfThreadEnrichers;
use App\Tests\Support\SharedLinks;
use Symfony\Component\Clock\MockClock;

final class SelfThreadFolderTest extends DbTestCase
{
    private const string AUTHOR = 'https://mastodon.example/@a';
    private const string ROOT = self::AUTHOR . '/1';

    public function testEachReplyBecomesAContinuationOfThePreviousOne(): void
    {
        $root = $this->root();

        $this->folder()->fold($root, self::chain(
            self::reply('2', '<p>The rule extends…</p>'),
            self::reply('3', '<p>And more.</p>'),
        ));
        $this->entityManager->flush();

        $first = $this->storedAt('2');
        $second = $this->storedAt('3');
        self::assertSame($root, $first->getParent());
        self::assertSame($first, $second->getParent());
        self::assertSame('<p>The rule extends…</p>', $first->getText()->getContentHtml());
        self::assertSame('<p>And more.</p>', $second->getText()->getContentHtml());
    }

    public function testAReplyWithoutAnAddressEndsTheFold(): void
    {
        $root = $this->root();

        $this->folder()->fold($root, self::chain(
            self::reply('2', '<p>one</p>'),
            self::replyAt(null, '<p>no address</p>'),
            self::reply('4', '<p>three</p>'),
        ));
        $this->entityManager->flush();

        self::assertSame([self::AUTHOR . '/2'], $this->continuationUrls());
    }

    public function testAReplysCardLandsOnItsContinuationAndRaisesTheRoot(): void
    {
        $root = $this->root();
        $this->entityManager->persist(new LinkCard($root, 0, SharedLinks::of(
            $this->entityManager,
            self::card('https://root.example/'),
        )));
        $this->entityManager->flush();

        $this->folder()->fold($root, self::chain(
            self::reply('2', '<p>one</p>', self::card('https://one.example/')),
            self::reply('3', '<p>two</p>', self::card('https://two.example/')),
        ));
        $this->entityManager->flush();

        self::assertSame(ShareKind::Link, $root->getShareKind());
        self::assertSame(['https://root.example/'], $this->cardUrlsOf($root));
        self::assertSame(['https://one.example/'], $this->cardUrlsOf($this->storedAt('2')));
        self::assertSame(['https://two.example/'], $this->cardUrlsOf($this->storedAt('3')));
    }

    public function testARootThatSharesSomethingKeepsItsKind(): void
    {
        $root = $this->root();
        $root->setShareKind(ShareKind::Media);

        $this->folder()->fold($root, self::chain(self::reply('2', '', self::card('https://a.example/'))));

        self::assertSame(ShareKind::Media, $root->getShareKind());
    }

    public function testATextOnlyChainLeavesTheKindAlone(): void
    {
        $root = $this->root();

        $this->folder()->fold($root, self::chain(self::reply('2', '<p>more</p>')));

        self::assertNull($root->getShareKind());
    }

    public function testTheChainsLengthIsStoredOnTheRoot(): void
    {
        $root = $this->root();

        $this->folder()->fold($root, new SelfReplyChainModel([self::reply('2', '<p>one</p>')], 6));

        self::assertSame(6, $root->selectDiscussionCounts()->getSelfReplyCount());
    }

    public function testAShorterReadKeepsTheLongerCount(): void
    {
        $root = $this->root();
        $root->selectDiscussionCounts()->recordSelfReplyCount(6);

        $this->folder()->fold($root, self::chain(self::reply('2', '<p>one</p>')));

        self::assertSame(6, $root->selectDiscussionCounts()->getSelfReplyCount());
    }

    public function testAReplysMediaIsStoredOnItsContinuation(): void
    {
        $root = $this->root();
        $medium = new EntryMedium('https://cdn.example/a.jpg', 'image', 640, 480, null, 'A photo');

        $this->folder()->fold($root, self::chain(new EntryCommentModel(
            new CommentAuthorModel('A', null, null, null),
            self::AUTHOR . '/2',
            null,
            '<p>look</p>',
            true,
            new CommentEmbedsModel([$medium]),
        )));
        $this->entityManager->flush();

        self::assertEquals([$medium], $this->storedAt('2')->getMedia());
    }

    public function testAStoredReplyIsLinkedInsteadOfCopied(): void
    {
        $root = $this->root();
        $stored = $this->persistEntry(self::AUTHOR . '/2');

        $this->folder()->fold($root, self::chain(
            self::reply('2', '<p>one</p>'),
            self::reply('3', '<p>two</p>'),
        ));
        $this->entityManager->flush();

        self::assertSame($root, $stored->getParent());
        self::assertSame($stored, $this->storedAt('3')->getParent());
        self::assertSame(3, $this->entryCount());
    }

    public function testAStoredReplyWithoutAUrlHashIsFoundByItsGuid(): void
    {
        $root = $this->root();
        $at = new \DateTimeImmutable('2026-10-10 08:00:00');
        $stored = new Entry($this->feed(), self::AUTHOR . '/2', null, 'Post', $at, $at);
        $stored->setAuthor(new EntryAuthor('A', self::AUTHOR));
        $this->entityManager->persist($stored);
        $this->entityManager->flush();

        $this->folder()->fold($root, self::chain(self::reply('2', '<p>one</p>')));
        $this->entityManager->flush();

        self::assertSame($root, $stored->getParent());
        self::assertSame(2, $this->entryCount());
    }

    public function testFoldingTheSameThreadAgainStoresNothingNew(): void
    {
        $root = $this->root();
        $chain = self::chain(self::reply('2', '<p>one</p>'), self::reply('3', '<p>two</p>'));
        $this->folder()->fold($root, $chain);
        $this->entityManager->flush();

        $this->folder()->fold($root, $chain);
        $this->entityManager->flush();

        self::assertSame(3, $this->entryCount());
        self::assertSame($this->storedAt('2'), $this->storedAt('3')->getParent());
    }

    public function testAStoredReplyThatCannotBeLinkedEndsTheFold(): void
    {
        $root = $this->root();
        $stranger = $this->persistEntry(
            self::AUTHOR . '/2',
            new EntryAuthor('Stranger', 'https://mastodon.example/@b'),
        );

        $this->folder()->fold($root, self::chain(
            self::reply('2', '<p>one</p>'),
            self::reply('3', '<p>two</p>'),
        ));
        $this->entityManager->flush();

        self::assertNull($stranger->getParent());
        self::assertSame(2, $this->entryCount());
    }

    private function folder(): SelfThreadFolder
    {
        return SelfThreadEnrichers::folder($this->entityManager, new MockClock('2026-10-17 12:00:00', 'UTC'));
    }

    private static function chain(EntryCommentModel ...$replies): SelfReplyChainModel
    {
        return new SelfReplyChainModel(array_values($replies), \count($replies));
    }

    private static function card(string $url): LinkCardContent
    {
        return new LinkCardContent($url, 'Title', null, null, 'site.example');
    }

    private static function reply(string $status, string $html, ?LinkCardContent $card = null): EntryCommentModel
    {
        return self::replyAt(self::AUTHOR . '/' . $status, $html, $card);
    }

    private static function replyAt(?string $url, string $html, ?LinkCardContent $card = null): EntryCommentModel
    {
        return new EntryCommentModel(
            new CommentAuthorModel('A', null, null, null),
            $url,
            new \DateTimeImmutable('2026-10-17 10:00:00'),
            $html,
            true,
            new CommentEmbedsModel([], $card),
        );
    }

    private function root(): Entry
    {
        return $this->persistEntry(self::ROOT);
    }

    private function persistEntry(string $url, ?EntryAuthor $author = null): Entry
    {
        $feed = $this->feed();
        $at = new \DateTimeImmutable('2026-10-10 08:00:00');
        $entry = new Entry($feed, $url, $url, 'Post', $at, $at, EntryUrlHashes::production()->hashEntryUrl($url, $url));
        $entry->setAuthor($author ?? new EntryAuthor('A', self::AUTHOR));
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function feed(): Feed
    {
        $feed = $this->entityManager->getRepository(Feed::class)->findOneBy([]);
        if ($feed instanceof Feed) {
            return $feed;
        }
        $feed = new Feed('https://mastodon.example/@a.rss');
        $this->entityManager->persist($feed);

        return $feed;
    }

    private function storedAt(string $status): Entry
    {
        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy([
            'location.url' => self::AUTHOR . '/' . $status,
        ]);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry;
    }

    /** @return list<string> */
    private function continuationUrls(): array
    {
        /** @var list<string> $urls */
        $urls = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT url FROM entry WHERE parent_id IS NOT NULL ORDER BY id',
        );

        return $urls;
    }

    private function entryCount(): int
    {
        return $this->entityManager->getRepository(Entry::class)->count([]);
    }

    /** @return list<string> */
    private function cardUrlsOf(Entry $entry): array
    {
        /** @var list<string> $urls */
        $urls = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT l.url FROM link_card c JOIN shared_link l ON l.id = c.shared_link_id'
            . ' WHERE c.entry_id = ? ORDER BY c.position',
            [$entry->requireId()],
        );

        return $urls;
    }
}
