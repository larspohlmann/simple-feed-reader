<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\EntryMedium;
use App\Entity\EntryOrigin;
use App\Entity\Feed;
use App\Entity\LinkCardContent;
use App\Entity\QuotedPostContent;
use App\Entity\QuotedPostReference;
use App\Entity\SavedEntryOrigin;
use App\Enum\EntryTrait;
use App\Enum\ShareKind;
use App\Repository\EntryBatchInserter;
use App\Repository\LinkCardRepository;
use App\Repository\PendingImageVerificationRepository;
use App\Service\Operations\Backup\Dto\BackupLine\EntryLine;
use App\Tests\DbTestCase;
use App\Tests\Support\PostEnrichers;
use App\Tests\Support\ShortAddresses;
use PHPUnit\Framework\Attributes\DataProviderExternal;

final class EntryBatchInserterTest extends DbTestCase
{
    /**
     * Sentinel default for entryLine()'s $url: distinguishes "not given"
     * (generate one from the guid) from an explicit `null`, which `??`
     * cannot do.
     */
    private const string GENERATED_URL = "\0generated";

    private function createFeed(string $url): int
    {
        $feed = new Feed($url);
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        return $feed->requireId();
    }

    /** @param list<LinkCardContent> $linkCards */
    private function entryLine(
        string $guid,
        string $title = 'Entry',
        ?string $url = self::GENERATED_URL,
        ?string $imageUrl = null,
        bool $titleDerived = false,
        ?string $shareKind = null,
        array $linkCards = [],
        ?QuotedPostContent $quote = null,
        ?EntryOrigin $origin = null,
    ): EntryLine {
        return new EntryLine(
            feedUrl: 'https://batch.example/feed.xml',
            guid: $guid,
            guidHash: hash('sha256', $guid),
            url: $url === self::GENERATED_URL ? 'https://batch.example/' . $guid : $url,
            title: $title,
            author: 'Ann Author',
            summary: 'sum',
            contentHtml: '<p>body</p>',
            imageUrl: $imageUrl,
            imageWidth: 640,
            imageHeight: null,
            publishedAt: new \DateTimeImmutable('2026-08-01T10:00:00+00:00'),
            createdAt: new \DateTimeImmutable('2026-08-02T00:00:00+00:00'),
            effectiveDate: new \DateTimeImmutable('2026-08-01T10:00:00+00:00'),
            titleDerived: $titleDerived,
            shareKind: $shareKind,
            linkCards: $linkCards,
            quote: $quote,
            origin: $origin,
        );
    }

    private function inserter(): EntryBatchInserter
    {
        $inserter = self::getContainer()->get(EntryBatchInserter::class);
        self::assertInstanceOf(EntryBatchInserter::class, $inserter);

        return $inserter;
    }

    private function pendingImageVerificationRepository(): PendingImageVerificationRepository
    {
        $repository = self::getContainer()->get(PendingImageVerificationRepository::class);
        self::assertInstanceOf(PendingImageVerificationRepository::class, $repository);

        return $repository;
    }

    public function testInsertsMoreRowsThanOneStatementHolds(): void
    {
        $feedId = $this->createFeed('https://batch.example/feed.xml');
        $lines = [];
        for ($index = 0; $index < 501; ++$index) {
            $lines[] = $this->entryLine('guid-' . $index, 'Entry ' . $index);
        }

        $this->inserter()->insert($feedId, $lines, []);

        $this->entityManager->clear();
        $rows = $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feedId]);
        self::assertCount(501, $rows);
    }

    public function testARowRoundTripsFieldForFieldThroughTheOrm(): void
    {
        $feedId = $this->createFeed('https://batch.example/feed.xml');

        $this->inserter()->insert($feedId, [$this->entryLine('one-guid', 'One')], []);

        $this->entityManager->clear();
        $entry = $this->entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['guid.hash' => hash('sha256', 'one-guid')]);
        self::assertInstanceOf(Entry::class, $entry);
        self::assertSame('one-guid', $entry->getGuid());
        self::assertSame('https://batch.example/one-guid', $entry->getUrl());
        self::assertSame('One', $entry->getTitle());
        self::assertSame('Ann Author', $entry->getAuthor()->getName());
        self::assertSame('sum', $entry->getText()->getSummary());
        self::assertSame('<p>body</p>', $entry->getText()->getContentHtml());
        self::assertNull($entry->getImageUrl());
        self::assertSame(640, $entry->getImageWidth());
        self::assertNull($entry->getImageHeight());
        self::assertSame('2026-08-01 10:00:00', $entry->getPublishedAt()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-08-02 00:00:00', $entry->getCreatedAt()->format('Y-m-d H:i:s'));
        self::assertSame('2026-08-01 10:00:00', $entry->getEffectiveDate()->format('Y-m-d H:i:s'));
    }

    public function testARestoredRowKeepsWhatItShares(): void
    {
        $feedId = $this->createFeed('https://batch.example/feed.xml');

        $this->inserter()->insert($feedId, [
            $this->entryLine('media-guid', shareKind: 'media'),
            $this->entryLine('plain-guid'),
        ], []);

        $this->entityManager->clear();
        $repository = $this->entityManager->getRepository(Entry::class);
        $media = $repository->findOneBy(['guid.hash' => hash('sha256', 'media-guid')]);
        $plain = $repository->findOneBy(['guid.hash' => hash('sha256', 'plain-guid')]);
        self::assertInstanceOf(Entry::class, $media);
        self::assertInstanceOf(Entry::class, $plain);
        self::assertSame(ShareKind::Media, $media->getShareKind());
        self::assertNull($plain->getShareKind());
    }

    public function testARestoredRowKeepsItsQuotedPost(): void
    {
        $feedId = $this->createFeed('https://batch.example/feed.xml');
        $card = new LinkCardContent('https://news.example/s', 'Story', 'D', 'https://news.example/s.jpg', 'news');
        $quote = new QuotedPostContent(
            'https://bsky.app/profile/q.bsky.social/post/3k',
            'Quoted Person',
            'q.bsky.social',
            'https://cdn.example/q.jpg',
            new \DateTimeImmutable('2026-10-13 21:07:00', new \DateTimeZone('UTC')),
            "quoted\ntext",
            [new EntryMedium('https://cdn.example/1.jpg', 'image', 1200, 675)],
            new QuotedPostReference('https://bsky.app/profile/n/post/9', 'n.bsky.social'),
            $card,
        );

        $this->inserter()->insert($feedId, [
            $this->entryLine('quote-guid', shareKind: 'quote', quote: $quote),
            $this->entryLine('plain-guid'),
        ], PostEnrichers::sharedLinkWriter($this->entityManager)->ensureLinkIds([$card]));

        $this->entityManager->clear();
        $repository = $this->entityManager->getRepository(Entry::class);
        $quoting = $repository->findOneBy(['guid.hash' => hash('sha256', 'quote-guid')]);
        $plain = $repository->findOneBy(['guid.hash' => hash('sha256', 'plain-guid')]);
        self::assertInstanceOf(Entry::class, $quoting);
        self::assertInstanceOf(Entry::class, $plain);
        self::assertEquals($quote, $quoting->getQuotedPost());
        self::assertSame(ShareKind::Quote, $quoting->getShareKind());
        self::assertNull($plain->getQuotedPost());
    }

    public function testARestoredQuoteWithoutANestedQuoteKeepsNone(): void
    {
        $feedId = $this->createFeed('https://batch.example/feed.xml');
        $quote = new QuotedPostContent('https://bsky.app/profile/q/post/3k', 'Q', 'q', null, null, 'hi', [], null);

        $this->inserter()->insert($feedId, [$this->entryLine('quote-guid', shareKind: 'quote', quote: $quote)], []);

        $this->entityManager->clear();
        $quoting = $this->entityManager->getRepository(Entry::class)
            ->findOneBy(['guid.hash' => hash('sha256', 'quote-guid')]);
        self::assertInstanceOf(Entry::class, $quoting);
        self::assertEquals($quote, $quoting->getQuotedPost());
        self::assertNull($quoting->getQuotedPost()?->nestedQuote);
    }

    public function testARestoredRowKeepsWhetherItsTitleWasDerived(): void
    {
        $feedId = $this->createFeed('https://batch.example/feed.xml');

        $this->inserter()->insert($feedId, [
            $this->entryLine('derived-guid', titleDerived: true),
            $this->entryLine('given-guid'),
        ], []);

        $this->entityManager->clear();
        $repository = $this->entityManager->getRepository(Entry::class);
        $derived = $repository->findOneBy(['guid.hash' => hash('sha256', 'derived-guid')]);
        $given = $repository->findOneBy(['guid.hash' => hash('sha256', 'given-guid')]);
        self::assertInstanceOf(Entry::class, $derived);
        self::assertInstanceOf(Entry::class, $given);
        self::assertTrue($derived->isTitleDerived());
        self::assertFalse($given->isTitleDerived());
    }

    public function testAnEmptyListDoesNothing(): void
    {
        $this->inserter()->insert(999, [], []);

        $this->addToAssertionCount(1);
    }

    public function testARestoredImageIsNotQueuedForVerification(): void
    {
        $feedId = $this->createFeed('https://batch.example/feed.xml');

        $this->inserter()->insert($feedId, [
            $this->entryLine('with-image', imageUrl: 'https://batch.example/image.jpg'),
        ], []);

        self::assertSame([], $this->pendingImageVerificationRepository()->findPendingImageVerification(10));
    }

    public function testRecomputesTheStableUrlHashForEveryInsertedRow(): void
    {
        $feedId = $this->createFeed('https://hash.example/feed.xml');
        $this->inserter()->insert($feedId, [
            $this->entryLine(guid: 'a', url: 'https://hash.example/one?utm_source=rss'),
            $this->entryLine(guid: 'b', url: null),
        ], []);

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT guid, url_hash FROM entry WHERE feed_id = ? ORDER BY guid',
            [$feedId],
        );

        self::assertSame(
            hash('sha256', 'https://hash.example/one'),
            $rows[0]['url_hash'],
            'A decorated URL must hash to its normalised form, exactly as ingest hashes it.',
        );
        self::assertNull($rows[1]['url_hash'], 'A url-less entry dedupes on guid alone.');
    }

    #[DataProviderExternal(ShortAddresses::class, 'provideAddresses')]
    public function testMarksARestoredShort(string $url, bool $isShort): void
    {
        $feedId = $this->createFeed('https://batch.example/feed.xml');

        $this->inserter()->insert($feedId, [$this->entryLine('one-guid', url: $url)], []);

        $this->entityManager->clear();
        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $feedId]);
        self::assertInstanceOf(Entry::class, $entry);
        self::assertSame($isShort, $entry->getLocation()->getTraits()->has(EntryTrait::YouTubeShort));
    }

    public function testRecomputesTheImageUrlHashForEveryInsertedRow(): void
    {
        $feedId = $this->createFeed('https://hash.example/feed.xml');
        $this->inserter()->insert($feedId, [
            $this->entryLine(guid: 'a', imageUrl: 'https://hash.example/image.jpg'),
            $this->entryLine(guid: 'b'),
        ], []);

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT guid, image_url_hash FROM entry WHERE feed_id = ? ORDER BY guid',
            [$feedId],
        );

        self::assertSame(hash('sha256', 'https://hash.example/image.jpg'), $rows[0]['image_url_hash']);
        self::assertNull($rows[1]['image_url_hash']);
    }

    public function testInsertsTheLinkCardsOfTheEntriesItWasGiven(): void
    {
        $feedId = $this->createFeed('https://batch.example/feed.xml');
        $withCards = $this->entryLine('with-cards', linkCards: [
            new LinkCardContent('https://example.com/a', 'A', 'About A', 'https://example.com/a.jpg', 'Example'),
            new LinkCardContent('https://example.com/b', 'B', null, null, 'example.com'),
        ]);
        $without = $this->entryLine('without-cards');
        $this->inserter()->insert($feedId, [$withCards, $without], []);
        $entryIdsByGuidHash = $this->entryIdsByGuidHash($feedId);

        $linkIds = PostEnrichers::sharedLinkWriter($this->entityManager)->ensureLinkIds($withCards->linkCards);

        $this->inserter()->insertLinkCards($entryIdsByGuidHash, [$withCards, $without], $linkIds);

        $linkCards = self::getContainer()->get(LinkCardRepository::class);
        self::assertInstanceOf(LinkCardRepository::class, $linkCards);
        $stored = $linkCards->contentsByEntryIds(array_values($entryIdsByGuidHash));
        self::assertEquals($withCards->linkCards, $stored[$entryIdsByGuidHash[$withCards->guidHash]]);
        self::assertArrayNotHasKey($entryIdsByGuidHash[$without->guidHash], $stored);
    }

    public function testRestoredEntriesAreKeyedLikeIngestedOnes(): void
    {
        $outletFeedId = $this->createFeed('https://batch.example/feed.xml');
        $postFeed = new Feed('https://mastodon.social/@alice.rss');
        $this->entityManager->persist($postFeed);
        $this->entityManager->flush();
        $card = new LinkCardContent('https://example.com/a', 'A', null, null, 'example.com');
        $outletLine = $this->entryLine('outlet');
        $postLine = $this->entryLine('post', linkCards: [$card]);
        $linkIds = PostEnrichers::sharedLinkWriter($this->entityManager)->ensureLinkIds([$card]);
        $this->inserter()->insert($outletFeedId, [$outletLine], []);
        $this->inserter()->insert($postFeed->requireId(), [$postLine], $linkIds);
        $entryIds = [...$this->entryIdsByGuidHash($outletFeedId), ...$this->entryIdsByGuidHash($postFeed->requireId())];
        $this->inserter()->insertLinkCards($entryIds, [$postLine], $linkIds);

        $this->inserter()->keyArticles(array_values($entryIds));

        $connection = $this->entityManager->getConnection();
        self::assertSame(
            $connection->fetchOne('SELECT url_hash FROM entry WHERE id = ?', [$entryIds[$outletLine->guidHash]]),
            $connection->fetchOne('SELECT article_hash FROM entry WHERE id = ?', [$entryIds[$outletLine->guidHash]]),
        );
        self::assertSame(
            $connection->fetchOne('SELECT url_hash FROM shared_link WHERE url = ?', ['https://example.com/a']),
            $connection->fetchOne('SELECT article_hash FROM entry WHERE id = ?', [$entryIds[$postLine->guidHash]]),
        );
    }

    public function testKeyingARestoredBatchLeavesEveryOtherEntryKeyAsItWas(): void
    {
        $restoredFeedId = $this->createFeed('https://batch.example/feed.xml');
        $otherOutletId = $this->createFeed('https://other.example/feed.xml');
        $postFeed = new Feed('https://mastodon.social/@alice.rss');
        $this->entityManager->persist($postFeed);
        $this->entityManager->flush();
        $keyedPostLine = $this->entryLine('keyed-post');
        $unkeyedOutletLine = $this->entryLine('unkeyed-outlet');
        $this->inserter()->insert($restoredFeedId, [$this->entryLine('restored')], []);
        $this->inserter()->insert($otherOutletId, [$unkeyedOutletLine], []);
        $this->inserter()->insert($postFeed->requireId(), [$keyedPostLine], []);
        $connection = $this->entityManager->getConnection();
        $postId = $this->entryIdsByGuidHash($postFeed->requireId())[$keyedPostLine->guidHash];
        $connection->executeStatement('UPDATE entry SET article_hash = ? WHERE id = ?', [str_repeat('a', 64), $postId]);
        $outletId = $this->entryIdsByGuidHash($otherOutletId)[$unkeyedOutletLine->guidHash];
        $connection->executeStatement('UPDATE entry SET article_hash = NULL WHERE id = ?', [$outletId]);

        $this->inserter()->keyArticles(array_values($this->entryIdsByGuidHash($restoredFeedId)));

        self::assertSame(
            str_repeat('a', 64),
            $connection->fetchOne('SELECT article_hash FROM entry WHERE id = ?', [$postId]),
        );
        self::assertNull($connection->fetchOne('SELECT article_hash FROM entry WHERE id = ?', [$outletId]));
    }

    public function testStoresTheOriginOfASavedFeedsEntry(): void
    {
        $feedId = $this->createFeed('https://batch.example/feed.xml');
        $line = $this->entryLine('saved-copy', origin: new EntryOrigin('Source', 'https://source.example/favicon.ico'));
        $this->inserter()->insert($feedId, [$line], []);

        $this->inserter()->insertOrigins($this->entryIdsByGuidHash($feedId), [$line], 'saved:1');

        self::assertSame(1, $this->entityManager->getRepository(SavedEntryOrigin::class)->count([]));
    }

    public function testDropsACraftedOriginOnAnOrdinaryFeedsEntry(): void
    {
        $feedId = $this->createFeed('https://batch.example/feed.xml');
        $line = $this->entryLine('crafted', origin: new EntryOrigin('Source', 'https://evil.example/favicon.ico'));
        $this->inserter()->insert($feedId, [$line], []);

        $this->inserter()->insertOrigins($this->entryIdsByGuidHash($feedId), [$line], 'https://batch.example/feed.xml');

        self::assertSame(0, $this->entityManager->getRepository(SavedEntryOrigin::class)->count([]));
    }

    /** @return array<string, int> */
    private function entryIdsByGuidHash(int $feedId): array
    {
        $ids = [];
        foreach ($this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feedId]) as $entry) {
            $ids[$entry->getGuidHash()] = $entry->requireId();
        }

        return $ids;
    }
}
