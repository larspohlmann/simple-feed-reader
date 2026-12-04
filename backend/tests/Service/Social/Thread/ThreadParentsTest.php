<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Thread;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\Feed;
use App\Enum\ShareKind;
use App\Service\Foundation\Url\EntryUrlHash;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Social\BlueskyPost\Support\AtPostUri;
use App\Service\Social\Thread\ThreadParents;
use App\Tests\DbTestCase;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use App\Tests\Support\StoresThreads;
use App\Tests\Support\ThreadChains;

final class ThreadParentsTest extends DbTestCase
{
    use StoresThreads;

    private const string AUTHOR = 'https://bsky.app/profile/did:plc:author';
    private const string POST = self::AUTHOR . '/post/';
    private const string OTHER_AUTHOR = 'https://bsky.app/profile/did:plc:other';

    private RecordingSearchIndexWriter $searchIndex;

    protected function setUp(): void
    {
        parent::setUp();
        $this->searchIndex = new RecordingSearchIndexWriter();
    }

    public function testItLinksAReplyToItsParentInTheSameFeed(): void
    {
        $feed = $this->persistFeed();
        $parent = $this->persistPost($feed, self::POST . '1', self::AUTHOR);
        $reply = $this->persistPost($feed, self::POST . '2', self::AUTHOR);

        $linked = $this->threadParents()->linkToParent($reply, 'https://BSKY.app/profile/did:plc:author/post/1');

        self::assertTrue($linked);
        self::assertSame($parent, $reply->getParent());
        self::assertSame([[$reply->requireId()]], $this->searchIndex->forgets);
    }

    public function testAParentInAnotherFeedIsNotTaken(): void
    {
        $this->persistPost($this->persistFeed(), self::POST . '1', self::AUTHOR);
        $reply = $this->persistPost(
            $this->persistFeed('https://example.com/other.xml'),
            self::POST . '2',
            self::AUTHOR,
        );

        self::assertFalse($this->threadParents()->linkToParent($reply, self::POST . '1'));
        self::assertNull($reply->getParent());
        self::assertSame([], $this->searchIndex->forgets);
    }

    public function testAnotherAuthorsReplyStaysARoot(): void
    {
        $feed = $this->persistFeed();
        $this->persistPost($feed, self::POST . '1', self::AUTHOR);
        $reply = $this->persistPost($feed, 'https://bsky.app/profile/did:plc:other/post/2', self::OTHER_AUTHOR);

        self::assertFalse($this->threadParents()->linkToParent($reply, self::POST . '1'));
        self::assertNull($reply->getParent());
    }

    public function testItRefusesTheEntryItselfAndItsDescendants(): void
    {
        $feed = $this->persistFeed();
        $first = $this->persistPost($feed, self::POST . '1', self::AUTHOR);
        $second = $this->persistPost($feed, self::POST . '2', self::AUTHOR);

        self::assertFalse($this->threadParents()->linkToParent($first, self::POST . '1'));
        self::assertNull($first->getParent());

        $first->setParent($second);
        self::assertFalse($this->threadParents()->linkToParent($second, self::POST . '1'));
        self::assertNull($second->getParent());
    }

    public function testAnEntryThatAlreadyHasAParentKeepsIt(): void
    {
        $feed = $this->persistFeed();
        $first = $this->persistPost($feed, self::POST . '1', self::AUTHOR);
        $second = $this->persistPost($feed, self::POST . '2', self::AUTHOR);
        $third = $this->persistPost($feed, self::POST . '3', self::AUTHOR);
        $third->setParent($first);

        self::assertFalse($this->threadParents()->linkToParent($third, self::POST . '2'));
        self::assertSame($first, $third->getParent());
        self::assertNull($second->getParent());
    }

    public function testTheRootCountsTheChainDepth(): void
    {
        $feed = $this->persistFeed();
        $root = $this->persistPost($feed, self::POST . '1', self::AUTHOR);
        $first = $this->persistPost($feed, self::POST . '2', self::AUTHOR);
        $first->setParent($root);
        $second = $this->persistPost($feed, self::POST . '3', self::AUTHOR);

        self::assertTrue($this->threadParents()->linkToParent($second, self::POST . '2'));
        self::assertSame(2, $root->selectDiscussionCounts()->getSelfReplyCount());
        self::assertSame(0, $first->selectDiscussionCounts()->getSelfReplyCount());

        $longer = $this->persistPost($feed, self::POST . '10', self::AUTHOR);
        $longer->selectDiscussionCounts()->recordSelfReplyCount(5);
        $reply = $this->persistPost($feed, self::POST . '11', self::AUTHOR);

        self::assertTrue($this->threadParents()->linkToParent($reply, self::POST . '10'));
        self::assertSame(5, $longer->selectDiscussionCounts()->getSelfReplyCount());
    }

    public function testLinkingNewestFirstGivesTheRootTheWholeChain(): void
    {
        $feed = $this->persistFeed();
        $root = $this->persistPost($feed, self::POST . '1', self::AUTHOR);
        $first = $this->persistPost($feed, self::POST . '2', self::AUTHOR);
        $second = $this->persistPost($feed, self::POST . '3', self::AUTHOR);
        $second->setShareKind(ShareKind::Link);

        self::assertTrue($this->threadParents()->linkToParent($second, self::POST . '2'));
        self::assertTrue($this->threadParents()->linkToParent($first, self::POST . '1'));

        self::assertSame(2, $root->selectDiscussionCounts()->getSelfReplyCount());
        self::assertSame(ShareKind::Link, $root->getShareKind());
    }

    public function testABlueskyParentIsFoundByTheHashIngestStored(): void
    {
        $feed = $this->persistFeed();
        $guid = 'at://did:plc:author/app.bsky.feed.post/3parent';
        $handleUrl = 'https://bsky.app/profile/author.bsky.social/post/3parent';
        $urlHash = $this->entryUrlHash()->hashEntryUrlInFeed($guid, $handleUrl, $feed->getSiteUrl());
        $published = new \DateTimeImmutable('2026-12-04 10:00:00');
        $parent = new Entry($feed, $guid, $handleUrl, 'Parent', $published, $published, $urlHash);
        $parent->setAuthor(new EntryAuthor(null, self::AUTHOR));
        $this->entityManager->persist($parent);
        $reply = $this->persistPost($feed, self::POST . '3reply', self::AUTHOR);
        $parentUrl = AtPostUri::webUrl($guid);
        self::assertNotNull($parentUrl);

        self::assertTrue($this->threadParents()->linkToParent($reply, $parentUrl));
        self::assertSame($parent, $reply->getParent());
    }

    public function testLinkingUnderAStoredEntryTakesItAsTheParent(): void
    {
        $feed = $this->persistFeed();
        $parent = $this->persistPost($feed, self::POST . '1', self::AUTHOR);
        $reply = $this->persistPost($feed, self::POST . '2', self::AUTHOR);

        self::assertTrue($this->threadParents()->linkUnder($reply, $parent));
        self::assertSame($parent, $reply->getParent());
        self::assertSame(1, $parent->selectDiscussionCounts()->getSelfReplyCount());
        self::assertSame([[$reply->requireId()]], $this->searchIndex->forgets);
    }

    public function testLinkingUnderAnEntryOfAnotherFeedIsRefused(): void
    {
        $parent = $this->persistPost($this->persistFeed(), self::POST . '1', self::AUTHOR);
        $reply = $this->persistPost(
            $this->persistFeed('https://example.com/other.xml'),
            self::POST . '2',
            self::AUTHOR,
        );

        self::assertFalse($this->threadParents()->linkUnder($reply, $parent));
        self::assertNull($reply->getParent());
    }

    public function testALinkedCardRaisesTheRootsShareKind(): void
    {
        $feed = $this->persistFeed();
        $root = $this->persistPost($feed, self::POST . '1', self::AUTHOR);
        $reply = $this->persistPost($feed, self::POST . '2', self::AUTHOR);
        $reply->setShareKind(ShareKind::Link);

        self::assertTrue($this->threadParents()->linkToParent($reply, self::POST . '1'));
        self::assertSame(ShareKind::Link, $root->getShareKind());
    }

    public function testARootsOwnShareKindStays(): void
    {
        $feed = $this->persistFeed();
        $root = $this->persistPost($feed, self::POST . '1', self::AUTHOR);
        $root->setShareKind(ShareKind::Quote);
        $reply = $this->persistPost($feed, self::POST . '2', self::AUTHOR);
        $reply->setShareKind(ShareKind::Link);
        $plainRoot = $this->persistPost($feed, self::POST . '3', self::AUTHOR);
        $plainReply = $this->persistPost($feed, self::POST . '4', self::AUTHOR);

        self::assertTrue($this->threadParents()->linkToParent($reply, self::POST . '1'));
        self::assertTrue($this->threadParents()->linkToParent($plainReply, self::POST . '3'));
        self::assertSame(ShareKind::Quote, $root->getShareKind());
        self::assertNull($plainRoot->getShareKind());
    }

    private function persistPost(Feed $feed, string $url, string $authorUrl): Entry
    {
        $published = new \DateTimeImmutable('2026-12-04 10:00:00');
        $entry = new Entry($feed, $url, $url, $url, $published, $published, (new UrlNormalizer())->hash($url));
        $entry->setAuthor(new EntryAuthor(null, $authorUrl));
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function entryUrlHash(): EntryUrlHash
    {
        $entryUrlHash = self::getContainer()->get(EntryUrlHash::class);
        self::assertInstanceOf(EntryUrlHash::class, $entryUrlHash);

        return $entryUrlHash;
    }

    private function threadParents(): ThreadParents
    {
        return ThreadChains::parents($this->entityManager, $this->searchIndex);
    }
}
