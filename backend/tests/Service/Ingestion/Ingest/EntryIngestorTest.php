<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Ingest;

use App\Entity\Discussion;
use App\Entity\DiscussionCounts;
use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Headline;
use App\Entity\ImageRendition;
use App\Enum\CommentsLoad;
use App\Enum\FeedLanguage;
use App\Enum\FeedPlatform;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Service\Ingestion\Ingest\EntryIngestor;
use App\Service\Ingestion\Ingest\Pass\FeedIngestContext;
use App\Service\Ingestion\Ingest\PlatformEntryRule\RedditEntryRule;
use App\Service\Ingestion\Ingest\PlatformEntryRules;
use App\Service\Ingestion\Parser\Model\FeedMediaKind;
use App\Service\Ingestion\Parser\Model\ParsedAttachmentModel;
use App\Service\Ingestion\Parser\Model\ParsedEntryMediaModel;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Ingestion\Parser\Model\ParsedFeedModel;
use App\Service\Ingestion\Parser\Model\ParsedMediaBundleModel;
use App\Service\Ingestion\Parser\Model\ParsedMediumModel;
use App\Service\Ingestion\Parser\Model\VisualMediaKind;
use App\Service\Outbound\Image\Model\DeclaredImageModel;
use App\Tests\DbTestCase;
use App\Tests\Support\EntryIngestors;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;

final class EntryIngestorTest extends DbTestCase
{
    private EntryIngestor $ingestor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ingestor = $this->ingestorWith(new PlatformEntryRules([]));
    }

    private function ingestorWith(PlatformEntryRules $rules): EntryIngestor
    {
        return EntryIngestors::withPlatformRules($this->entityManager, new MockClock('2026-09-21 12:00:00'), $rules);
    }

    private function parsedEntryAt(string $guid, string $url): ParsedEntryModel
    {
        return new ParsedEntryModel(
            guid: $guid,
            url: $url,
            headline: Headline::fromFeed('Title'),
            author: null,
            summary: null,
            contentHtml: '<p>body</p>',
            publishedAt: null,
        );
    }

    public function testPersistsFeedMediaWithTheLeadAsFirstVisualAndAnAttachment(): void
    {
        $feed = $this->feed();
        $parsed = new ParsedEntryModel(
            guid: 'g-media',
            url: 'https://example.com/ep',
            headline: Headline::fromFeed('Episode'),
            author: null,
            summary: null,
            contentHtml: '<p>body</p>',
            publishedAt: null,
            media: new ParsedEntryMediaModel(
                new DeclaredImageModel('https://i/lead.jpg', 800, 600),
                new ParsedMediaBundleModel(
                    [new ParsedMediumModel('https://i/extra.jpg', VisualMediaKind::Image)],
                    [new ParsedAttachmentModel(
                        'https://cdn/ep.mp3',
                        FeedMediaKind::Audio,
                        'audio/mpeg',
                        3723,
                        4200000,
                    )],
                ),
            ),
        );

        $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [$parsed]), self::context());
        $this->entityManager->flush();
        $this->entityManager->clear();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $feed]);
        self::assertInstanceOf(Entry::class, $entry);
        $media = $entry->getMedia();
        self::assertCount(2, $media);
        self::assertSame('https://i/lead.jpg', $media[0]->url);
        self::assertSame($entry->getImageUrl(), $media[0]->url);
        self::assertSame('https://i/extra.jpg', $media[1]->url);

        $attachments = $entry->getAttachments();
        self::assertCount(1, $attachments);
        self::assertSame('https://cdn/ep.mp3', $attachments[0]->url);
        self::assertSame(3723, $attachments[0]->durationInSeconds);
    }

    public function testAnHttpLeadIsUpgradedInMediaJustLikeTheStoredImage(): void
    {
        $feed = $this->feed();
        $parsed = new ParsedEntryModel(
            guid: 'g-http-lead',
            url: 'https://example.com/http-lead',
            headline: Headline::fromFeed('Title'),
            author: null,
            summary: null,
            contentHtml: '<p>body</p>',
            publishedAt: null,
            media: new ParsedEntryMediaModel(new DeclaredImageModel('http://files.example/lead.jpg', 800, 600)),
        );

        $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [$parsed]), self::context());
        $this->entityManager->flush();
        $this->entityManager->clear();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $feed]);
        self::assertInstanceOf(Entry::class, $entry);
        $media = $entry->getMedia();
        self::assertCount(1, $media);
        self::assertSame('https://files.example/lead.jpg', $media[0]->url);
        self::assertSame($entry->getImageUrl(), $media[0]->url);
    }

    public function testAnHttpNonLeadMediumIsLeftOutOfMedia(): void
    {
        $feed = $this->feed();
        $parsed = new ParsedEntryModel(
            guid: 'g-http-medium',
            url: 'https://example.com/http-medium',
            headline: Headline::fromFeed('Title'),
            author: null,
            summary: null,
            contentHtml: '<p>body</p>',
            publishedAt: null,
            media: new ParsedEntryMediaModel(
                new DeclaredImageModel('https://i/lead.jpg', 800, 600),
                new ParsedMediaBundleModel([new ParsedMediumModel('http://i/extra.jpg', VisualMediaKind::Image)]),
            ),
        );

        $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [$parsed]), self::context());
        $this->entityManager->flush();
        $this->entityManager->clear();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $feed]);
        self::assertInstanceOf(Entry::class, $entry);
        $media = $entry->getMedia();
        self::assertCount(1, $media);
        self::assertSame('https://i/lead.jpg', $media[0]->url);
    }

    /**
     * BBC appends a revision counter to its GUID (`…#0`, `…#1`, …) while the
     * article URL stays stable, so a re-fetch of the same article carries a new
     * GUID hash. Keying dedup on the stable URL is what stops the second row.
     */
    public function testARevisedGuidWithTheSameUrlDoesNotCreateASecondRow(): void
    {
        $feed = $this->feed();
        $url = 'https://www.bbc.com/news/articles/ckg4424zd7go';

        $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [
            $this->parsedEntryAt('https://www.bbc.com/news/articles/ckg4424zd7go#0', $url),
        ]), self::context());
        $this->entityManager->flush();

        $created = $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [
            $this->parsedEntryAt('https://www.bbc.com/news/articles/ckg4424zd7go#1', $url),
        ]), self::context());
        $this->entityManager->flush();

        self::assertCount(0, $created);
        self::assertCount(1, $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feed]));
    }

    public function testTrackingParametersThatVaryPerFetchDoNotDefeatDedup(): void
    {
        $feed = $this->feed();

        $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [
            $this->parsedEntryAt('guid-a', 'https://www.bbc.com/news/x?at_medium=RSS&at_campaign=rss'),
        ]), self::context());
        $this->entityManager->flush();

        $created = $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [
            $this->parsedEntryAt('guid-b', 'https://www.bbc.com/news/x?at_medium=email'),
        ]), self::context());
        $this->entityManager->flush();

        self::assertCount(0, $created);
        self::assertCount(1, $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feed]));
    }

    /** Several stored articles return in one fetch with revised GUIDs: each is matched by URL, not just the first. */
    public function testRefetchingSeveralStoredArticlesWithRevisedGuidsCreatesNoNewRows(): void
    {
        $feed = $this->feed();
        $first = 'https://www.bbc.com/news/articles/aaa';
        $second = 'https://www.bbc.com/news/articles/bbb';

        $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [
            $this->parsedEntryAt('aaa#0', $first),
            $this->parsedEntryAt('bbb#0', $second),
        ]), self::context());
        $this->entityManager->flush();

        $created = $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [
            $this->parsedEntryAt('aaa#1', $first),
            $this->parsedEntryAt('bbb#1', $second),
        ]), self::context());
        $this->entityManager->flush();

        self::assertCount(0, $created);
        self::assertCount(2, $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feed]));
    }

    public function testTwoItemsWithTheSameUrlInOneBatchCreateOnlyOneRow(): void
    {
        $feed = $this->feed();
        $url = 'https://www.bbc.com/news/articles/abc';

        $created = $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [
            $this->parsedEntryAt('abc#0', $url),
            $this->parsedEntryAt('abc#1', $url),
        ]), self::context());
        $this->entityManager->flush();

        self::assertCount(1, $created);
        self::assertCount(1, $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feed]));
    }

    /** Simplecast podcasts link every episode to the show page, which is the feed's own site URL (#2562). */
    public function testEpisodesThatAllLinkToTheShowPageAreEachStored(): void
    {
        $feed = $this->feed();
        $showPage = 'https://www.zeit.de/serie/ok-america';

        $this->ingestor->ingest($feed, new ParsedFeedModel(null, $showPage, null, null, [
            $this->parsedEntryAt('episode-1', $showPage),
        ]), self::context());
        $this->entityManager->flush();

        $created = $this->ingestor->ingest($feed, new ParsedFeedModel(null, $showPage, null, null, [
            $this->parsedEntryAt('episode-3', $showPage),
            $this->parsedEntryAt('episode-2', $showPage),
            $this->parsedEntryAt('episode-1', $showPage),
        ]), self::context());
        $this->entityManager->flush();

        self::assertCount(2, $created);
        self::assertCount(3, $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feed]));
        self::assertNull($created[0]->getLocation()->getUrlHash());
        self::assertSame($showPage, $created[0]->getUrl());
    }

    public function testDifferentUrlsWithDifferentGuidsRemainSeparate(): void
    {
        $feed = $this->feed();

        $created = $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [
            $this->parsedEntryAt('g1', 'https://example.com/story?id=42'),
            $this->parsedEntryAt('g2', 'https://example.com/story?id=43'),
        ]), self::context());
        $this->entityManager->flush();

        self::assertCount(2, $created);
        self::assertCount(2, $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feed]));
    }

    public function testUrlLessEntriesStillDedupeByGuid(): void
    {
        $feed = $this->feed();
        $item = new ParsedEntryModel('only-guid', null, Headline::fromFeed('Title'), null, null, '<p>body</p>', null);

        $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [$item]), self::context());
        $this->entityManager->flush();

        $created = $this->ingestor
            ->ingest($feed, new ParsedFeedModel(null, null, null, null, [$item]), self::context());
        $this->entityManager->flush();

        self::assertCount(0, $created);
        self::assertCount(1, $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feed]));
    }

    public function testStoresTheParsedDiscussion(): void
    {
        $parsed = new ParsedEntryModel(
            guid: 'g-1',
            url: 'https://blog.example/post',
            headline: Headline::fromFeed('Post'),
            author: null,
            summary: null,
            contentHtml: '<p>Body</p>',
            publishedAt: null,
            discussion: Discussion::withCommentsFeed(
                'https://blog.example/post#c',
                'https://blog.example/post/feed/',
                CommentsLoad::Manual,
            ),
        );

        $entry = $this->ingestOne($parsed);

        self::assertSame('https://blog.example/post/feed/', $entry->getDiscussion()->commentsFeedUrl);
        self::assertSame(CommentsLoad::Manual, $entry->getDiscussion()->commentsLoad);
    }

    public function testArticleGetsNoItem(): void
    {
        $entry = $this->ingestOne(
            $this->parsedEntryAt('g-article', 'https://blog.example/post')
                ->withDiscussionCounts(DiscussionCounts::fromScoreAndComments(null, 6)),
        );

        self::assertNull($entry->getCanonicalItem());
        self::assertSame(6, $entry->selectDiscussionCounts()->getCommentCount());
    }

    public function testALemmyThreadIsLinkedToItsItemWithItsCounts(): void
    {
        $entry = $this->ingestOne(
            $this->parsedEntryAt('https://lemmy.world/post/7', 'https://lemmy.world/post/7')
                ->asDiscussionThread(Discussion::platformThread('https://lemmy.world/post/7'))
                ->withDiscussionCounts(DiscussionCounts::fromScoreAndComments(11, 6)),
        );

        self::assertSame(11, $entry->getCanonicalItem()?->getScore());
        self::assertSame(6, $entry->selectDiscussionCounts()->getCommentCount());
    }

    public function testAppliesPlatformRulesBeforePersisting(): void
    {
        $ingestor = $this->ingestorWith(new PlatformEntryRules([new RedditEntryRule()]));
        $footer = ' &#32; submitted by &#32; <a href="https://www.reddit.com/user/someone"> /u/someone </a> <br/>'
            . ' <span><a href="https://example.com/a">[link]</a></span> &#32;'
            . ' <span><a href="https://www.reddit.com/r/PHP/comments/1abc/t/">[comments]</a></span>';
        $parsed = new ParsedEntryModel(
            guid: 't3_1abc',
            url: 'https://www.reddit.com/r/PHP/comments/1abc/t/',
            headline: Headline::fromFeed('Title'),
            author: null,
            summary: null,
            contentHtml: '<p>body</p>' . $footer,
            publishedAt: null,
        );
        $feed = $this->feed();

        $ingestor->ingest($feed, new ParsedFeedModel('Feed', null, null, null, [$parsed]), self::context());
        $this->entityManager->flush();
        $this->entityManager->clear();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $feed]);
        self::assertInstanceOf(Entry::class, $entry);
        self::assertNull($entry->getUrl());
        self::assertSame(CommentsLoad::Auto, $entry->getDiscussion()->commentsLoad);
    }

    public function testAGermanPageRecordsGerman(): void
    {
        $feed = $this->feed();

        $this->ingestLanguagePage($feed, self::languagePage('german'));

        self::assertSame(FeedLanguage::German, $feed->getLanguage());
    }

    public function testARecordedLanguageIsKeptOnLaterRefreshes(): void
    {
        $feed = $this->feed();
        $this->ingestLanguagePage($feed, self::languagePage('german'));

        $this->ingestLanguagePage($feed, self::languagePage('french', declared: 'fr'));

        self::assertSame(FeedLanguage::German, $feed->getLanguage());
        self::assertNull($feed->getPlatform());
    }

    public function testADeclaredLanguageOutsideTheFourGivesWayToTheGuess(): void
    {
        $feed = $this->feed();

        $this->ingestLanguagePage($feed, self::languagePage('french', declared: 'it'));

        self::assertSame(FeedLanguage::French, $feed->getLanguage());
    }

    public function testASocialApiFeedRecordsNoLanguage(): void
    {
        $feed = $this->feed();
        $feed->setSourceFormat(SourceFormat::MASTODON_API);

        $this->ingestLanguagePage($feed, self::languagePage('german'));

        self::assertNull($feed->getLanguage());
    }

    public function testAMastodonProfileRssFeedRecordsItsLanguage(): void
    {
        $feed = $this->feed();
        $feed->classifyAs(SocialNetwork::Mastodon);

        $this->ingestLanguagePage($feed, self::languagePage('german'));

        self::assertSame(FeedLanguage::German, $feed->getLanguage());
    }

    private function ingestLanguagePage(Feed $feed, ParsedFeedModel $parsed): void
    {
        $this->ingestor->ingest($feed, $parsed, self::context());
        $this->entityManager->flush();
    }

    private static function languagePage(
        string $language,
        ?int $entries = null,
        ?string $declared = null,
    ): ParsedFeedModel {
        $fixture = (string) file_get_contents(__DIR__ . '/../../../Fixtures/language/' . $language . '.txt');
        $blocks = \array_slice(explode("\n\n", trim($fixture)), 0, $entries);
        $parsed = [];
        foreach ($blocks as $index => $block) {
            $lines = explode("\n", $block, 2);
            $parsed[] = new ParsedEntryModel(
                $language . '-' . $index . '-' . ($entries ?? 'all'),
                'https://news.test/' . $language . '/' . $index . '/' . ($entries ?? 'all'),
                Headline::fromFeed($lines[0]),
                null,
                $lines[1] ?? null,
                '<p>body</p>',
                null,
            );
        }

        return new ParsedFeedModel('A feed', null, null, null, $parsed, declaredLanguage: $declared);
    }

    private function ingestOne(ParsedEntryModel $parsedEntry): Entry
    {
        $feed = $this->feed();
        $this->ingestor->ingest($feed, new ParsedFeedModel('Feed', null, null, null, [$parsedEntry]), self::context());
        $this->entityManager->flush();
        $this->entityManager->clear();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $feed]);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry;
    }

    private function feed(): Feed
    {
        $feed = new Feed('https://example.com/feed');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        return $feed;
    }

    private static function fetchedAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-07-21T12:00:00Z');
    }

    /**
     * A first-fetch context (no previous fetch), which is all these ingestion
     * mechanics tests need — the effective-date policy itself is exercised by
     * testAnArticleTheFeedAlreadyServedKeepsItsPublishedDate() below.
     */
    private static function context(): FeedIngestContext
    {
        return new FeedIngestContext(self::fetchedAt(), null);
    }

    private function effectiveDateOf(Feed $feed, string $guid): string
    {
        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $feed, 'guid.value' => $guid]);
        self::assertNotNull($entry);

        return $entry->getEffectiveDate()->format('Y-m-d H:i:s');
    }

    public function testDeclaredRenditionsPersistBesideTheImage(): void
    {
        $feed = $this->feed();
        $this->ingestor->ingest($feed, new ParsedFeedModel('T', null, null, null, [
            $this->parsedEntryWithImage('with-ladder', new DeclaredImageModel('https://i/x-1024.jpg', 1024, 683, [
                new ImageRendition('https://i/x-1024.jpg', 1024),
                new ImageRendition('http://i/x-300.jpg', 300),
            ])),
        ]), self::context());
        $this->entityManager->flush();
        $this->entityManager->clear();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'with-ladder']);
        self::assertNotNull($entry);
        self::assertEquals(
            [new ImageRendition('https://i/x-300.jpg', 300), new ImageRendition('https://i/x-1024.jpg', 1024)],
            $entry->getImage()->getRenditions(),
        );
    }

    private function parsedEntryWithImage(string $guid, ?DeclaredImageModel $image): ParsedEntryModel
    {
        return new ParsedEntryModel(
            guid: $guid,
            url: null,
            headline: Headline::fromFeed('Title'),
            author: null,
            summary: null,
            contentHtml: '<p>body</p>',
            publishedAt: null,
            media: new ParsedEntryMediaModel($image),
        );
    }

    private function parsedEntry(string $guid, string $title, ?string $contentHtml = null): ParsedEntryModel
    {
        return new ParsedEntryModel(
            guid: $guid,
            url: 'https://example.com/' . $guid,
            headline: Headline::fromFeed($title),
            author: 'Author',
            summary: '<p>A &amp; B summary</p>',
            contentHtml: $contentHtml ?? '<p>Body</p><script>evil()</script>',
            publishedAt: new \DateTimeImmutable('2026-07-20 08:00:00'),
        );
    }

    public function testAllEntriesInOneIngestCallShareTheFetchedAtTimestamp(): void
    {
        $feed = new Feed('https://example.com/feed');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        $fetchedAt = new \DateTimeImmutable('2026-07-21T12:00:00Z');
        $parsed = new ParsedFeedModel(null, null, null, null, [
            $this->parsedEntry('g1', 'One'),
            $this->parsedEntry('g2', 'Two'),
            $this->parsedEntry('g3', 'Three'),
        ]);

        $this->ingestor->ingest($feed, $parsed, new FeedIngestContext($fetchedAt, null));
        $this->entityManager->flush();

        $entries = $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feed]);
        self::assertCount(3, $entries);
        foreach ($entries as $entry) {
            self::assertSame($fetchedAt->getTimestamp(), $entry->getCreatedAt()->getTimestamp());
        }
    }

    /** @param array<string, ?string> $publishedAtByGuid in document order */
    #[DataProvider('batchesInDocumentOrder')]
    public function testABatchListsItsNewestEntryFirst(array $publishedAtByGuid, string $listed): void
    {
        $feed = $this->feed();
        $parsed = new ParsedFeedModel(null, null, null, null, array_map(
            static fn (string $guid, ?string $publishedAt): ParsedEntryModel => new ParsedEntryModel(
                guid: $guid,
                url: 'https://example.com/' . $guid,
                headline: Headline::fromFeed($guid),
                author: null,
                summary: null,
                contentHtml: '<p>body</p>',
                publishedAt: $publishedAt === null ? null : new \DateTimeImmutable($publishedAt),
            ),
            array_keys($publishedAtByGuid),
            array_values($publishedAtByGuid),
        ));

        $this->ingestor->ingest($feed, $parsed, new FeedIngestContext(
            new \DateTimeImmutable('2026-08-14 12:00:00'),
            new \DateTimeImmutable('2026-08-14 06:00:00'),
        ));
        $this->entityManager->flush();

        $entries = $this->entityManager->getRepository(Entry::class)
            ->findBy(['feed' => $feed], ['dates.effectiveDate' => 'DESC', 'id' => 'DESC']);
        self::assertSame(
            $listed,
            implode(' ', array_map(static fn (Entry $entry): string => $entry->getGuid(), $entries)),
        );
    }

    /** @return iterable<string, array{array<string, ?string>, string}> */
    public static function batchesInDocumentOrder(): iterable
    {
        yield 'newest first, as most feeds are' => [
            ['ten' => '2026-08-14 10:00:00', 'nine' => '2026-08-14 09:00:00', 'eight' => '2026-08-14 08:00:00'],
            'ten nine eight',
        ];
        yield 'oldest first' => [
            ['eight' => '2026-08-14 08:00:00', 'nine' => '2026-08-14 09:00:00', 'ten' => '2026-08-14 10:00:00'],
            'ten nine eight',
        ];
        yield 'equal dates keep the order of the document' => [
            ['first' => '2026-08-14 10:00:00', 'second' => '2026-08-14 10:00:00', 'eleven' => '2026-08-14 11:00:00'],
            'eleven first second',
        ];
        yield 'an undated entry counts as published at the fetch' => [
            ['ten' => '2026-08-14 10:00:00', 'undated' => null, 'eight' => '2026-08-14 08:00:00', 'also' => null],
            'undated also ten eight',
        ];
    }

    public function testIngestsNewEntriesSanitizedAndDeduped(): void
    {
        $feed = new Feed('https://example.com/feed');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        $parsed = new ParsedFeedModel('Feed Title', 'https://example.com/', 'Desc', null, [
            $this->parsedEntry('g1', 'One'),
            $this->parsedEntry('g2', 'Two'),
            $this->parsedEntry('g1', 'Duplicate of one'),
        ]);

        $created = $this->ingestor->ingest($feed, $parsed, self::context());
        $this->entityManager->flush();

        self::assertCount(2, $created);
        $entries = $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feed]);
        self::assertCount(2, $entries);

        $first = $entries[0];
        self::assertStringContainsString('<p>Body</p>', (string) $first->getText()->getContentHtml());
        self::assertStringNotContainsString('script', (string) $first->getText()->getContentHtml());
        self::assertSame('A & B summary', $first->getText()->getSummary());
        self::assertSame('Feed Title', $feed->getTitle());
        self::assertSame('https://example.com/', $feed->getSiteUrl());
    }

    public function testSecondIngestOnlyAddsUnseenGuids(): void
    {
        $feed = new Feed('https://example.com/feed');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [
            $this->parsedEntry('g1', 'One'),
        ]), self::context());
        $this->entityManager->flush();

        $created = $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [
            $this->parsedEntry('g1', 'One again'),
            $this->parsedEntry('g3', 'Three'),
        ]), self::context());
        $this->entityManager->flush();

        self::assertCount(1, $created);
        self::assertCount(2, $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feed]));
    }

    public function testSameGuidInDifferentFeedsAreSeparateEntries(): void
    {
        $feedA = new Feed('https://a.example.com/feed');
        $feedB = new Feed('https://b.example.com/feed');
        $this->entityManager->persist($feedA);
        $this->entityManager->persist($feedB);
        $this->entityManager->flush();

        $parsed = new ParsedFeedModel(null, null, null, null, [$this->parsedEntry('shared-guid', 'Shared')]);
        self::assertCount(1, $this->ingestor->ingest($feedA, $parsed, self::context()));
        self::assertCount(1, $this->ingestor->ingest($feedB, $parsed, self::context()));
        $this->entityManager->flush();

        self::assertCount(1, $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feedA]));
        self::assertCount(1, $this->entityManager->getRepository(Entry::class)->findBy(['feed' => $feedB]));
    }

    public function testOverlongFieldsAreTruncatedToColumnLimits(): void
    {
        $feed = new Feed('https://example.com/feed');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        $parsed = new ParsedFeedModel(str_repeat('T', 900), null, null, null, [
            new ParsedEntryModel(
                guid: 'long',
                url: 'https://example.com/' . str_repeat('u', 3000),
                headline: Headline::fromFeed(str_repeat('t', 2000)),
                author: str_repeat('a', 500),
                summary: str_repeat('s', 2000),
                contentHtml: '<p>ok</p>',
                publishedAt: null,
            ),
        ]);

        $this->ingestor->ingest($feed, $parsed, self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $feed]);
        self::assertNotNull($entry);
        self::assertSame(1024, mb_strlen($entry->getTitle()));
        self::assertSame(255, mb_strlen((string) $entry->getAuthor()->getName()));
        self::assertSame(2048, mb_strlen((string) $entry->getUrl()));
        self::assertLessThanOrEqual(500, mb_strlen((string) $entry->getText()->getSummary()));
        self::assertSame(512, mb_strlen((string) $feed->getTitle()));
    }

    public function testOverlongFeedMetadataIsCutToItsColumns(): void
    {
        $feed = $this->feed();
        $parsed = new ParsedFeedModel(
            'A' . str_repeat('T', 899),
            'https://example.com/' . str_repeat('s', 3000),
            'D' . str_repeat('d', 4999),
            null,
            [],
        );

        $this->ingestor->ingest($feed, $parsed, self::context());

        self::assertSame('A' . str_repeat('T', 511), $feed->getTitle());
        self::assertSame('https://example.com/' . str_repeat('s', 2028), $feed->getSiteUrl());
        self::assertSame('D' . str_repeat('d', 3999), $feed->getDescription());
    }

    public function testAMultibyteFeedDescriptionIsCutByCharactersNotBytes(): void
    {
        $feed = $this->feed();

        $this->ingestor->ingest(
            $feed,
            new ParsedFeedModel('T', null, str_repeat('é', 4001), null, []),
            self::context(),
        );

        self::assertSame(str_repeat('é', 4000), $feed->getDescription());
    }

    public function testAMultibyteFeedTitleIsCutByCharactersNotBytes(): void
    {
        $feed = $this->feed();

        $parsed = new ParsedFeedModel(str_repeat('é', 600), null, null, null, []);

        $this->ingestor->ingest($feed, $parsed, self::context());

        self::assertSame(str_repeat('é', 512), $feed->getTitle());
    }

    public function testAMultibyteSiteUrlIsCutByCharactersNotBytes(): void
    {
        $feed = $this->feed();
        $parsed = new ParsedFeedModel(null, 'https://example.com/' . str_repeat('ä', 3000), null, null, []);

        $this->ingestor->ingest($feed, $parsed, self::context());

        self::assertSame('https://example.com/' . str_repeat('ä', 2028), $feed->getSiteUrl());
    }

    public function testAnItemWithoutUrlOrAuthorIsStoredWithBothNull(): void
    {
        $title = Headline::fromFeed('Title');
        $entry = $this->ingestOne(new ParsedEntryModel('no-url', null, $title, null, null, '<p>body</p>', null));

        self::assertNull($entry->getUrl());
        self::assertNull($entry->getLocation()->getUrlHash());
        self::assertNull($entry->getAuthor()->getName());
    }

    public function testPersistsTheFeedSuppliedImage(): void
    {
        $feed = $this->feed();
        $parsed = new ParsedFeedModel('T', null, null, null, [
            new ParsedEntryModel(
                guid: 'g1',
                url: 'https://x/1',
                headline: Headline::fromFeed('One'),
                author: null,
                summary: null,
                contentHtml: '<p>body</p>',
                publishedAt: null,
                media: new ParsedEntryMediaModel(new DeclaredImageModel('https://i/1.jpg', 948, 474)),
            ),
        ]);

        $this->ingestor->ingest($feed, $parsed, self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'g1']);
        self::assertNotNull($entry);
        self::assertSame('https://i/1.jpg', $entry->getImageUrl());
        self::assertSame(948, $entry->getImageWidth());
        self::assertSame(474, $entry->getImageHeight());
    }

    public function testMissingImageLeavesTheColumnsNull(): void
    {
        $feed = $this->feed();
        $parsed = new ParsedFeedModel('T', null, null, null, [
            new ParsedEntryModel('no-image', 'https://x/1', Headline::fromFeed('One'), null, null, '<p>body</p>', null),
        ]);

        $this->ingestor->ingest($feed, $parsed, self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'no-image']);
        self::assertNotNull($entry);
        self::assertNull($entry->getImageUrl());
        self::assertNull($entry->getImageWidth());
        self::assertNull($entry->getImageHeight());
    }

    public function testAnImageUrlOverTheColumnLimitIsDroppedRatherThanTruncated(): void
    {
        $feed = $this->feed();
        $overlongUrl = 'https://i/' . str_repeat('u', 2048) . '.jpg';
        $parsed = new ParsedFeedModel('T', null, null, null, [
            new ParsedEntryModel(
                guid: 'overlong-image',
                url: 'https://x/1',
                headline: Headline::fromFeed('One'),
                author: null,
                summary: null,
                contentHtml: '<p>body</p>',
                publishedAt: null,
                media: new ParsedEntryMediaModel(new DeclaredImageModel($overlongUrl, 100, 100)),
            ),
        ]);

        $this->ingestor->ingest($feed, $parsed, self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'overlong-image']);
        self::assertNotNull($entry);
        self::assertNull($entry->getImageUrl());
        self::assertNull($entry->getImageWidth());
        self::assertNull($entry->getImageHeight());
    }

    public function testProtocolRelativeImageUrlIsUpgradedToHttpsAndKept(): void
    {
        $feed = $this->feed();
        $this->ingestor->ingest($feed, new ParsedFeedModel('T', null, null, null, [
            $this->parsedEntryWithImage(
                'protocol-relative',
                new DeclaredImageModel('//i.example.com/img.jpg', 400, 300),
            ),
        ]), self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'protocol-relative']);
        self::assertNotNull($entry);
        self::assertSame('https://i.example.com/img.jpg', $entry->getImageUrl());
    }

    public function testHttpImageUrlIsUpgradedToHttpsAndKept(): void
    {
        $feed = $this->feed();
        $this->ingestor->ingest($feed, new ParsedFeedModel('T', null, null, null, [
            $this->parsedEntryWithImage('http-image', new DeclaredImageModel('http://i.example.com/img.jpg', 400, 300)),
        ]), self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'http-image']);
        self::assertNotNull($entry);
        self::assertSame('https://i.example.com/img.jpg', $entry->getImageUrl());
    }

    public function testAnHttpUpgradedImageIsLeftPendingVerification(): void
    {
        $feed = $this->feed();
        $this->ingestor->ingest($feed, new ParsedFeedModel('T', null, null, null, [
            $this->parsedEntryWithImage('http-pending', new DeclaredImageModel('http://i/x.jpg', 400, 300)),
        ]), self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'http-pending']);
        self::assertNotNull($entry);
        self::assertNull($entry->getImage()->getCheckedAt());
    }

    public function testAProtocolRelativeImageWithDimensionsStaysPending(): void
    {
        $feed = $this->feed();
        $this->ingestor->ingest($feed, new ParsedFeedModel('T', null, null, null, [
            $this->parsedEntryWithImage('protocol-relative-pending', new DeclaredImageModel('//i/x.jpg', 800, 450)),
        ]), self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)
            ->findOneBy(['guid.value' => 'protocol-relative-pending']);
        self::assertNotNull($entry);
        self::assertSame('https://i/x.jpg', $entry->getImageUrl());
        self::assertNull($entry->getImage()->getCheckedAt());
    }

    public function testANativeHttpsImageWithDeclaredDimensionsStaysPendingWithThoseDimensions(): void
    {
        $feed = $this->feed();
        $this->ingestor->ingest($feed, new ParsedFeedModel('T', null, null, null, [
            $this->parsedEntryWithImage('https-declared', new DeclaredImageModel('https://i/x.jpg', 400, 300)),
        ]), self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'https-declared']);
        self::assertNotNull($entry);
        self::assertNull($entry->getImage()->getCheckedAt());
        self::assertSame(0, $entry->getImage()->getVerifyAttempts());
        self::assertSame('https://i/x.jpg', $entry->getImageUrl());
        self::assertSame(400, $entry->getImageWidth());
        self::assertSame(300, $entry->getImageHeight());
    }

    public function testANativeHttpsImageMissingOneDimensionStaysPending(): void
    {
        $feed = $this->feed();
        $this->ingestor->ingest($feed, new ParsedFeedModel('T', null, null, null, [
            $this->parsedEntryWithImage('https-halfdims', new DeclaredImageModel('https://i/x.jpg', 400, null)),
        ]), self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'https-halfdims']);
        self::assertNotNull($entry);
        self::assertNull($entry->getImage()->getCheckedAt());
    }

    public function testANativeHttpsImageWithoutDimensionsStaysPending(): void
    {
        $feed = $this->feed();
        $this->ingestor->ingest($feed, new ParsedFeedModel('T', null, null, null, [
            $this->parsedEntryWithImage('https-nodims', new DeclaredImageModel('https://i/x.jpg', null, null)),
        ]), self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'https-nodims']);
        self::assertNotNull($entry);
        self::assertNull($entry->getImage()->getCheckedAt());
    }

    public function testDataUriImageIsDropped(): void
    {
        $feed = $this->feed();
        $this->ingestor->ingest($feed, new ParsedFeedModel('T', null, null, null, [
            $this->parsedEntryWithImage(
                'data-uri-image',
                new DeclaredImageModel('data:image/png;base64,AAAA', null, null),
            ),
        ]), self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'data-uri-image']);
        self::assertNotNull($entry);
        self::assertNull($entry->getImageUrl());
    }

    public function testSiteRelativeImageUrlIsDropped(): void
    {
        $feed = $this->feed();
        $this->ingestor->ingest($feed, new ParsedFeedModel('T', null, null, null, [
            $this->parsedEntryWithImage('site-relative-image', new DeclaredImageModel('/img/x.jpg', 400, 300)),
        ]), self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'site-relative-image']);
        self::assertNotNull($entry);
        self::assertNull($entry->getImageUrl());
    }

    public function testSummaryFallsBackToContentHtmlWhenFeedSummaryIsNull(): void
    {
        $feed = $this->feed();
        $parsed = new ParsedFeedModel('T', null, null, null, [
            new ParsedEntryModel(
                guid: 'fallback-summary',
                url: null,
                headline: Headline::fromFeed('One'),
                author: null,
                summary: null,
                contentHtml: '<p>Body text here.</p>',
                publishedAt: null,
            ),
        ]);

        $this->ingestor->ingest($feed, $parsed, self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'fallback-summary']);
        self::assertNotNull($entry);
        self::assertSame('Body text here.', $entry->getText()->getSummary());
    }

    public function testJunkContentHtmlYieldsNullSummaryNotTheJunkToken(): void
    {
        $feed = $this->feed();
        $parsed = new ParsedFeedModel('T', null, null, null, [
            new ParsedEntryModel(
                guid: 'junk-summary',
                url: null,
                headline: Headline::fromFeed('One'),
                author: null,
                summary: null,
                contentHtml: /** @lang TEXT */ '<a href="https://x"><img src="https://i/a.jpg"/></a> None',
                publishedAt: null,
            ),
        ]);

        $this->ingestor->ingest($feed, $parsed, self::context());
        $this->entityManager->flush();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['guid.value' => 'junk-summary']);
        self::assertNotNull($entry);
        self::assertNull($entry->getText()->getSummary());
    }

    public function testEmptyParsedFeedStillUpdatesMetadata(): void
    {
        $feed = new Feed('https://example.com/feed');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        $created = $this->ingestor
            ->ingest($feed, new ParsedFeedModel('New Title', null, null, null, []), self::context());

        self::assertCount(0, $created);
        self::assertSame('New Title', $feed->getTitle());
    }

    public function testABlueskyProfileFeedStoresOnlyTheDisplayNameAsItsTitle(): void
    {
        $feed = new Feed('https://bsky.app/profile/motherjones.com/rss');
        $feed->setTitle('@motherjones.com - Mother Jones');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        $this->ingestor->ingest(
            $feed,
            new ParsedFeedModel('@motherjones.com - Mother Jones', null, null, null, []),
            self::context(),
        );

        self::assertSame('Mother Jones', $feed->getTitle());
    }

    public function testNullMetadataDoesNotWipeExistingFeedFields(): void
    {
        $feed = new Feed('https://example.com/feed');
        $feed->setTitle('Existing Title');
        $feed->setSiteUrl('https://existing.example.com/');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();

        $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, []), self::context());

        self::assertSame('Existing Title', $feed->getTitle());
        self::assertSame('https://existing.example.com/', $feed->getSiteUrl());
    }

    public function testAFeedGeneratedBySubstackIsASubstack(): void
    {
        $feed = $this->feed();

        $parsed = new ParsedFeedModel('Example', null, null, null, [], 'Substack');

        $this->ingestor->ingest($feed, $parsed, self::context());

        self::assertSame(FeedPlatform::Substack, $feed->getPlatform());
    }

    public function testAFeedThatStopsNamingSubstackIsNoLongerOne(): void
    {
        $feed = $this->feed();
        $feed->recordTraits($feed->getTraits()->withPlatform(FeedPlatform::Substack));

        $this->ingestor->ingest($feed, new ParsedFeedModel('Example', null, null, null, []), self::context());

        self::assertNull($feed->getPlatform());
    }

    public function testAFetchStoresTheFeedImage(): void
    {
        $feed = $this->feed();
        $parsed = new ParsedFeedModel('Example', 'https://example.com/', 'Desc', 'https://example.com/logo.png', []);

        $this->ingestor->ingest($feed, $parsed, self::context());

        self::assertSame('https://example.com/logo.png', $feed->getImageUrl());
    }

    public function testALaterFetchWithoutAnImageKeepsTheStoredOne(): void
    {
        $feed = $this->feed();
        $feed->setImageUrl('https://example.com/logo.png');
        $parsed = new ParsedFeedModel('Example', 'https://example.com/', 'Desc', null, []);

        $this->ingestor->ingest($feed, $parsed, self::context());

        self::assertSame('https://example.com/logo.png', $feed->getImageUrl());
    }

    public function testAnArticleTheFeedAlreadyServedKeepsItsPublishedDate(): void
    {
        $feed = $this->feed();
        $parsed = new ParsedFeedModel(null, null, null, null, [
            new ParsedEntryModel(
                guid: 'old',
                url: 'https://example.com/old',
                headline: Headline::fromFeed('Old'),
                author: null,
                summary: null,
                contentHtml: '<p>body</p>',
                publishedAt: new \DateTimeImmutable('2020-03-01 00:00:00'),
            ),
            new ParsedEntryModel(
                guid: 'new',
                url: 'https://example.com/new',
                headline: Headline::fromFeed('New'),
                author: null,
                summary: null,
                contentHtml: '<p>body</p>',
                publishedAt: new \DateTimeImmutable('2026-08-14 07:30:00'),
            ),
        ]);

        $this->ingestor->ingest($feed, $parsed, new FeedIngestContext(
            new \DateTimeImmutable('2026-08-14 12:00:00'),
            new \DateTimeImmutable('2026-08-14 06:00:00'),
        ));
        $this->entityManager->flush();

        self::assertSame('2020-03-01 00:00:00', $this->effectiveDateOf($feed, 'old'));
        self::assertSame('2026-08-14 12:00:00', $this->effectiveDateOf($feed, 'new'));
    }

    public function testBodyLinkToTheFeedSiteBecomesTheDiscussion(): void
    {
        $feed = new Feed('https://bubbles.town/feed/votes/2');
        $feed->setSiteUrl('https://bubbles.town/');
        $this->entityManager->persist($feed);
        $this->entityManager->flush();
        $body = '<p><a href="https://bubbles.town/entry/44838426">🫧 Open on Bubbles</a></p>'
            . '<p>AI might break the encryption the financial system depends on.</p>';
        $parsed = new ParsedEntryModel(
            guid: 'g-bubbles',
            url: 'https://modelsandrisk.org/blog/x/',
            headline: Headline::fromFeed('Title'),
            author: null,
            summary: null,
            contentHtml: $body,
            publishedAt: null,
        );

        $this->ingestor->ingest($feed, new ParsedFeedModel(null, null, null, null, [$parsed]), self::context());
        $this->entityManager->flush();
        $this->entityManager->clear();

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $feed]);
        self::assertInstanceOf(Entry::class, $entry);
        self::assertSame('https://bubbles.town/entry/44838426', $entry->getDiscussion()->url);
        self::assertStringStartsWith('AI might', (string) $entry->getText()->getSummary());
    }
}
