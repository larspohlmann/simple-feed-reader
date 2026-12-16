<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\LinkCard;

use App\Entity\LinkCardContent;
use App\Entity\LinkLanguage;
use App\Entity\SharedLink;
use App\Enum\FeedLanguage;
use App\Enum\LanguageSource;
use App\Repository\SharedLinkRepository;
use App\Service\Content\LinkCard\LinkArticleReader;
use App\Service\Content\LinkCard\Model\NewSharedLinkModel;
use App\Service\Content\Reader\Media\EmbedProvider\YouTubeEmbedProvider;
use App\Service\Content\Reader\Media\EmbedProviders;
use App\Service\Content\Reader\Media\MediaMarkup;
use App\Service\Content\Reader\Model\ExtractionFailure;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\Model\PagePreviewModel;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Sanitize\TrailingBlankRemover;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Ingestion\Language\Factory\LanguageDetectionFactory;
use App\Service\Ingestion\Language\LanguageGuess;
use App\Service\Ingestion\Language\PreviewLanguage;
use App\Tests\DbTestCase;
use App\Tests\Support\FakeArticleExtractor;
use App\Tests\Support\PostEnrichers;

final class LinkArticleReaderTest extends DbTestCase
{
    private const string URL = 'https://example.com/a';
    private const string WATCH = 'https://www.youtube.com/watch?v=Xic3faS00Qs';
    private const string PLAYER_LINK = '<a href="https://www.youtube-nocookie.com/embed/Xic3faS00Qs"'
        . ' rel="noopener noreferrer" target="_blank">'
        . '<img src="https://i.ytimg.com/vi/Xic3faS00Qs/hqdefault.jpg" alt="Watch on YouTube" /></a>';

    private FakeArticleExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extractor = new FakeArticleExtractor();
    }

    public function testAnOkExtractionRefreshesTheRow(): void
    {
        $this->storeRow(null);
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));

        $result = $this->reader()->extract(self::URL);

        self::assertTrue($result->ok);
        self::assertEquals(
            new LinkCardContent(self::URL, 'Fresh', 'Now said', 'https://example.com/i.jpg', 'Example'),
            $this->storedRow()->preview(),
        );
    }

    public function testAPageWithoutAnImageKeepsTheStoredOne(): void
    {
        $this->sharedLinks()->insertMissing([new NewSharedLinkModel(
            (string) (new UrlNormalizer())->hash(self::URL),
            new LinkCardContent(self::URL, 'First', 'Said first', 'https://cdn.example/thumb.jpg', 'example.com'),
            null,
            new \DateTimeImmutable('2026-11-15 10:00:00'),
        )]);
        $this->extractor->willReturn(self::ok(new PagePreviewModel(self::URL, 'Fresh', null, null, 'Example', null)));

        $this->reader()->extract(self::URL);

        self::assertEquals(
            new LinkCardContent(self::URL, 'Fresh', 'Said first', 'https://cdn.example/thumb.jpg', 'Example'),
            $this->storedRow()->preview(),
        );
    }

    public function testATrackedAddressRefreshesItsRow(): void
    {
        $this->storeRow(null);
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));

        $this->reader()->extract(self::URL . '?utm_source=share');

        self::assertSame('Fresh', $this->storedRow()->preview()->title);
    }

    public function testAnUnsetLanguageIsFilledFromTheStatedTag(): void
    {
        $this->storeRow(null);
        $this->extractor->willReturn(self::ok(self::preview('Fresh', FeedLanguage::French)));

        $this->reader()->extract(self::URL);

        self::assertSame(FeedLanguage::French, $this->storedRow()->getLanguage());
        self::assertSame(LanguageSource::Stated, $this->storedRow()->getLanguageSource());
    }

    public function testAStatedTagReplacesAGuessedLanguage(): void
    {
        $this->storeRow(LinkLanguage::guessed(FeedLanguage::French));
        $this->extractor->willReturn(self::ok(self::preview('Fresh', FeedLanguage::English)));

        $this->reader()->extract(self::URL);

        self::assertSame(FeedLanguage::English, $this->storedRow()->getLanguage());
        self::assertSame(LanguageSource::Stated, $this->storedRow()->getLanguageSource());
        self::assertSame('Fresh', $this->storedRow()->preview()->title);
    }

    public function testAStatedLanguageIsKept(): void
    {
        $this->storeRow(LinkLanguage::stated(FeedLanguage::German));
        $this->extractor->willReturn(self::ok(self::preview('Fresh', FeedLanguage::English)));

        $this->reader()->extract(self::URL);

        self::assertSame(FeedLanguage::German, $this->storedRow()->getLanguage());
    }

    public function testAGuessedLanguageIsKeptWhenThePageStatesNone(): void
    {
        $this->storeRow(LinkLanguage::guessed(FeedLanguage::German));
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));

        $this->reader()->extract(self::URL);

        self::assertSame(FeedLanguage::German, $this->storedRow()->getLanguage());
        self::assertSame(LanguageSource::Guessed, $this->storedRow()->getLanguageSource());
    }

    public function testAFailedExtractionChangesNothing(): void
    {
        $this->storeRow(null);
        $failed = ExtractionResultModel::failed(self::URL, ExtractionFailure::Fetch, 'HTTP 403');
        $this->extractor->willReturn($failed);

        self::assertSame($failed, $this->reader()->extract(self::URL));
        self::assertSame('First', $this->storedRow()->preview()->title);
        self::assertNull($this->storedRow()->getLanguage());
    }

    public function testAnOkExtractionWithoutAStorablePreviewChangesNothing(): void
    {
        $this->storeRow(null);
        $this->extractor->willReturn(self::ok(self::preview('  ', FeedLanguage::French)));

        $this->reader()->extract(self::URL);

        self::assertSame('First', $this->storedRow()->preview()->title);
        self::assertNull($this->storedRow()->getLanguage());
    }

    public function testAnOkExtractionWithoutAPreviewChangesNothing(): void
    {
        $this->storeRow(null);
        $this->extractor->willReturn(
            ExtractionResultModel::ok(self::URL, 'Extracted', null, 'Example', '<p>B</p>', null),
        );

        self::assertTrue($this->reader()->extract(self::URL)->ok);
        self::assertSame('First', $this->storedRow()->preview()->title);
    }

    public function testAnOkExtractionStoresARowForAnUnknownPage(): void
    {
        $this->extractor->willReturn(self::ok(self::preview('Fresh', FeedLanguage::French)));

        $result = $this->reader()->extract(self::URL);

        self::assertTrue($result->ok);
        self::assertEquals(1, $this->countRows());
        $row = $this->storedRow();
        self::assertEquals(
            new LinkCardContent(self::URL, 'Fresh', 'Now said', 'https://example.com/i.jpg', 'Example'),
            $row->preview(),
        );
        self::assertSame(FeedLanguage::French, $row->getLanguage());
        self::assertSame(LanguageSource::Stated, $row->getLanguageSource());
    }

    public function testTheNewRowIsFoundUnderTheOpenedAddress(): void
    {
        $preview = new PagePreviewModel('https://landing.example/b', 'Fresh', null, null, 'Landing', null);
        $this->extractor->willReturn(self::ok($preview));

        $this->reader()->extract(self::URL);

        self::assertSame(self::URL, $this->storedRow()->preview()->url);
        self::assertSame('Landing', $this->storedRow()->preview()->siteName);
        self::assertEquals(1, $this->countRows());
    }

    public function testATrackedAddressStoresTheRowWithoutTracking(): void
    {
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));

        $this->reader()->extract(self::URL . '?utm_source=share');

        self::assertSame(self::URL, $this->storedRow()->preview()->url);
        self::assertEquals(1, $this->countRows());
    }

    public function testOpeningTwiceKeepsOneRowAndRefreshesIt(): void
    {
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));
        $this->reader()->extract(self::URL);
        $this->extractor->willReturn(self::ok(self::preview('Fresher', null)));

        $this->reader()->extract(self::URL . '?utm_source=share');

        self::assertEquals(1, $this->countRows());
        self::assertSame('Fresher', $this->storedRow()->preview()->title);
    }

    public function testAFragmentIsNotStoredWithTheOpenedAddress(): void
    {
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));

        $this->reader()->extract(self::URL . '#private-fragment');

        self::assertSame(self::URL, $this->storedRow()->preview()->url);
    }

    public function testTheSameAddressWithAFragmentFindsTheRow(): void
    {
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));
        $this->reader()->extract(self::URL);
        $this->extractor->willReturn(self::ok(self::preview('Fresher', null)));

        $this->reader()->extract(self::URL . '#section');

        self::assertEquals(1, $this->countRows());
        self::assertSame('Fresher', $this->storedRow()->preview()->title);
    }

    public function testALaterWriterOfThePlainAddressGetsThePlainAddress(): void
    {
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));
        $this->reader()->extract(self::URL . '#private-fragment');

        $link = PostEnrichers::sharedLinkWriter($this->entityManager)
            ->ensureLink(new LinkCardContent(self::URL, 'Feed card', null, null, 'Feed'), null);

        self::assertSame(self::URL, $link->preview()->url);
    }

    public function testAReopenedPageSurvivesTheSweep(): void
    {
        $this->storeRow(null);
        $now = new \DateTimeImmutable('2026-12-16 10:00:00');
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE shared_link SET unreferenced_since = ?',
            [$now->modify('-2 days')->format('Y-m-d H:i:s')],
        );
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));

        $this->reader()->extract(self::URL);
        $this->sharedLinks()->sweepUnreferenced($now, $now->modify('-1 day'));

        self::assertEquals(1, $this->countRows());
    }

    public function testAFailedExtractionStoresNoRow(): void
    {
        $this->extractor->willReturn(ExtractionResultModel::failed(self::URL, ExtractionFailure::Fetch, 'HTTP 403'));

        $this->reader()->extract(self::URL);

        self::assertEquals(0, $this->countRows());
    }

    public function testAPlayerPageStoresNoRow(): void
    {
        $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));

        $this->reader()->extract(self::WATCH);

        self::assertEquals(0, $this->countRows());
    }

    public function testAPreviewWithoutATitleStoresNoRow(): void
    {
        $this->extractor->willReturn(self::ok(self::preview('  ', FeedLanguage::French)));

        $this->reader()->extract(self::URL);

        self::assertEquals(0, $this->countRows());
    }

    public function testTheRowsUrlIsKept(): void
    {
        $this->storeRow(null);
        $preview = new PagePreviewModel('https://landing.example/b', 'Fresh', null, null, 'Landing', null);
        $this->extractor->willReturn(self::ok($preview));

        $this->reader()->extract(self::URL);

        self::assertSame(self::URL, $this->storedRow()->preview()->url);
        self::assertSame('Landing', $this->storedRow()->preview()->siteName);
    }

    public function testAPlayerPageOpensAsItsPlayerWithTheCardsText(): void
    {
        $this->storePlayerRow();
        $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));

        $result = $this->reader()->extract(self::WATCH);

        self::assertTrue($result->ok);
        self::assertSame(self::WATCH, $result->url);
        self::assertSame('A talk', $result->title);
        self::assertSame('YouTube', $result->siteName);
        self::assertSame(self::PLAYER_LINK . '<p>Said &lt;first&gt; &amp; more</p>', $result->contentHtml);
        self::assertSame('Said <first> & more', $result->excerpt);
        self::assertNull($result->preview);
    }

    public function testAPlayerPageWithoutARowIsTitledByItsProvider(): void
    {
        $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));

        $result = $this->reader()->extract(self::WATCH);

        self::assertSame('Watch on YouTube', $result->title);
        self::assertSame(self::PLAYER_LINK, $result->contentHtml);
        self::assertNull($result->siteName);
        self::assertSame(0, $this->countRows());
    }

    public function testAPlayerPageLeavesItsRowAlone(): void
    {
        $this->storePlayerRow();
        $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));

        $this->reader()->extract(self::WATCH);

        self::assertEquals(
            new LinkCardContent(self::WATCH, 'A talk', 'Said <first> & more', null, 'YouTube'),
            $this->storedRow(self::WATCH)->preview(),
        );
    }

    public function testABlankCardIsNotShownAroundAPlayerPage(): void
    {
        $this->storePlayerRow('  ', '  ');
        $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));

        $result = $this->reader()->extract(self::WATCH);

        self::assertSame('Watch on YouTube', $result->title);
        self::assertSame(self::PLAYER_LINK, $result->contentHtml);
        self::assertNull($result->excerpt);
    }

    public function testAPlayerPageNoProviderPlaysStaysFailed(): void
    {
        $failed = ExtractionResultModel::failed(self::URL, ExtractionFailure::PlayerPage);
        $this->extractor->willReturn($failed);

        self::assertSame($failed, $this->reader()->extract(self::URL));
    }

    private static function ok(PagePreviewModel $preview): ExtractionResultModel
    {
        return ExtractionResultModel::ok(
            url: self::URL,
            title: 'Extracted',
            byline: null,
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: null,
            preview: $preview,
        );
    }

    private static function preview(string $title, ?FeedLanguage $language): PagePreviewModel
    {
        return new PagePreviewModel(self::URL, $title, 'Now said', 'https://example.com/i.jpg', 'Example', $language);
    }

    private function storeRow(?LinkLanguage $language): void
    {
        $this->sharedLinks()->insertMissing([new NewSharedLinkModel(
            (string) (new UrlNormalizer())->hash(self::URL),
            new LinkCardContent(self::URL, 'First', null, null, 'example.com'),
            $language,
            new \DateTimeImmutable('2026-11-15 10:00:00'),
        )]);
    }

    private function storePlayerRow(string $title = 'A talk', string $description = 'Said <first> & more'): void
    {
        $this->sharedLinks()->insertMissing([new NewSharedLinkModel(
            (string) (new UrlNormalizer())->hash(self::WATCH),
            new LinkCardContent(self::WATCH, $title, $description, null, 'YouTube'),
            null,
            new \DateTimeImmutable('2026-11-15 10:00:00'),
        )]);
    }

    private function storedRow(string $url = self::URL): SharedLink
    {
        $this->entityManager->clear();
        $urlHash = (string) (new UrlNormalizer())->hash($url);
        $row = $this->sharedLinks()->byUrlHashes([$urlHash])[$urlHash] ?? null;
        self::assertInstanceOf(SharedLink::class, $row);

        return $row;
    }

    private function countRows(): mixed
    {
        return $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM shared_link');
    }

    private function sharedLinks(): SharedLinkRepository
    {
        return PostEnrichers::sharedLinks($this->entityManager);
    }

    private function reader(): LinkArticleReader
    {
        return new LinkArticleReader(
            $this->extractor,
            PostEnrichers::sharedLinkWriter($this->entityManager),
            new PreviewLanguage(new LanguageGuess(new LanguageDetectionFactory()->createForFeedLanguages())),
            $this->entityManager,
            new EmbedProviders([new YouTubeEmbedProvider()]),
            new MediaMarkup(),
            new EntrySanitizer(new TrailingBlankRemover()),
        );
    }
}
