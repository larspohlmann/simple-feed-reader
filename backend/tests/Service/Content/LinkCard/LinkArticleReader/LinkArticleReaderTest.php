<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\LinkCard\LinkArticleReader;

use App\Entity\LinkCardContent;
use App\Entity\LinkLanguage;
use App\Entity\OpenedPage;
use App\Entity\SharedLink;
use App\Entity\User;
use App\Enum\FeedLanguage;
use App\Enum\LanguageSource;
use App\Repository\SharedLinkRepository;
use App\Service\Content\ArticleSite\SiteIcon\PageSiteIcon;
use App\Service\Content\Chapter\EmbedDetails;
use App\Service\Content\Chapter\EmbedDetailsCache;
use App\Service\Content\Chapter\EmbedDetailsSource\EmbedDetailsSourceInterface;
use App\Service\Content\Chapter\Model\ChapteredEmbed;
use App\Service\Content\Chapter\Model\EmbedDescriptionModel;
use App\Service\Content\LinkCard\LinkArticleReader\LinkArticleReader;
use App\Service\Content\LinkCard\Model\NewSharedLinkModel;
use App\Service\Content\LinkCard\PlayerArticles;
use App\Service\Content\OpenedPage\OpenedPages as OpenedPagesService;
use App\Service\Content\Reader\Media\EmbedProvider\SoundCloudEmbedProvider;
use App\Service\Content\Reader\Media\EmbedProvider\YouTubeEmbedProvider;
use App\Service\Content\Reader\Media\EmbedProviders;
use App\Service\Content\Reader\Media\MediaMarkup;
use App\Service\Content\Reader\Model\ExtractionFailure;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\Model\PagePreviewModel;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Sanitize\TrailingBlankRemover;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Ingestion\Language\Factory\LanguageDetectionFactory;
use App\Service\Ingestion\Language\LanguageGuess;
use App\Service\Ingestion\Language\PreviewLanguage;
use App\Tests\DbTestCase;
use App\Tests\Service\Content\Chapter\CountingSource;
use App\Tests\Support\FakeArticleExtractor;
use App\Tests\Support\OpenedPages;
use App\Tests\Support\PostEnrichers;
use App\Tests\Support\SeedsUsers;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class LinkArticleReaderTest extends DbTestCase
{
    use SeedsUsers;

    private const string URL = 'https://example.com/a';
    private const string WATCH = 'https://www.youtube.com/watch?v=Xic3faS00Qs';
    private const string PLAYER_LINK = '<a href="https://www.youtube-nocookie.com/embed/Xic3faS00Qs"'
        . ' rel="noopener noreferrer" target="_blank">'
        . '<img src="https://i.ytimg.com/vi/Xic3faS00Qs/hqdefault.jpg" alt="Watch on YouTube" /></a>';
    private const string OPENED_AT = '2026-12-16 10:00:00';

    private FakeArticleExtractor $extractor;
    private MockClock $clock;
    private CountingSource $providerDetails;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extractor = new FakeArticleExtractor();
        $this->clock = new MockClock(self::OPENED_AT, 'UTC');
        $this->user = $this->user('link-reader@example.com');
        $this->providerDetails = CountingSource::failingWith(403);
    }

    public function testAnOkExtractionRefreshesTheRow(): void
    {
        $this->storeRow(null);
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));

        $result = $this->reader()->extract($this->user, self::URL);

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

        $this->reader()->extract($this->user, self::URL);

        self::assertEquals(
            new LinkCardContent(self::URL, 'Fresh', 'Said first', 'https://cdn.example/thumb.jpg', 'Example'),
            $this->storedRow()->preview(),
        );
    }

    public function testAnUnsetLanguageIsFilledFromTheStatedTag(): void
    {
        $this->storeRow(null);
        $this->extractor->willReturn(self::ok(self::preview('Fresh', FeedLanguage::French)));

        $this->reader()->extract($this->user, self::URL);

        self::assertSame(FeedLanguage::French, $this->storedRow()->getLanguage());
        self::assertSame(LanguageSource::Stated, $this->storedRow()->getLanguageSource());
    }

    public function testAStatedTagReplacesAGuessedLanguage(): void
    {
        $this->storeRow(LinkLanguage::guessed(FeedLanguage::French));
        $this->extractor->willReturn(self::ok(self::preview('Fresh', FeedLanguage::English)));

        $this->reader()->extract($this->user, self::URL);

        self::assertSame(FeedLanguage::English, $this->storedRow()->getLanguage());
        self::assertSame(LanguageSource::Stated, $this->storedRow()->getLanguageSource());
        self::assertSame('Fresh', $this->storedRow()->preview()->title);
    }

    public function testAStatedLanguageIsKept(): void
    {
        $this->storeRow(LinkLanguage::stated(FeedLanguage::German));
        $this->extractor->willReturn(self::ok(self::preview('Fresh', FeedLanguage::English)));

        $this->reader()->extract($this->user, self::URL);

        self::assertSame(FeedLanguage::German, $this->storedRow()->getLanguage());
    }

    public function testAGuessedLanguageIsKeptWhenThePageStatesNone(): void
    {
        $this->storeRow(LinkLanguage::guessed(FeedLanguage::German));
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));

        $this->reader()->extract($this->user, self::URL);

        self::assertSame(FeedLanguage::German, $this->storedRow()->getLanguage());
        self::assertSame(LanguageSource::Guessed, $this->storedRow()->getLanguageSource());
    }

    public function testAFailedExtractionChangesNothing(): void
    {
        $this->storeRow(null);
        $failed = ExtractionResultModel::failed(self::URL, ExtractionFailure::Fetch, 'HTTP 403');
        $this->extractor->willReturn($failed);

        self::assertSame($failed, $this->reader()->extract($this->user, self::URL));
        self::assertSame('First', $this->storedRow()->preview()->title);
        self::assertNull($this->storedRow()->getLanguage());
    }

    public function testAnOkExtractionWithoutAStorablePreviewChangesNothing(): void
    {
        $this->storeRow(null);
        $this->extractor->willReturn(self::ok(self::preview('  ', FeedLanguage::French)));

        $this->reader()->extract($this->user, self::URL);

        self::assertSame('First', $this->storedRow()->preview()->title);
        self::assertNull($this->storedRow()->getLanguage());
    }

    public function testAnOkExtractionWithoutAPreviewChangesNothing(): void
    {
        $this->storeRow(null);
        $this->extractor->willReturn(
            ExtractionResultModel::ok(self::URL, 'Extracted', null, 'Example', '<p>B</p>', null),
        );

        self::assertTrue($this->reader()->extract($this->user, self::URL)->ok);
        self::assertSame('First', $this->storedRow()->preview()->title);
    }

    public function testAnotherSpellingOfACardStoresThePageForTheUser(): void
    {
        $this->storeRow(null);
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));

        $this->reader()->extract($this->user, self::URL . '?utm_source=share');

        self::assertSame('First', $this->storedRow()->preview()->title);
        self::assertSame('Fresh', $this->requirePage(self::URL . '?utm_source=share')->getTitle());
    }

    public function testAnOkExtractionStoresAnUnknownPageForTheUser(): void
    {
        $preview = new PagePreviewModel('https://landing.example/b', 'Fresh', null, null, 'L', FeedLanguage::French);
        $this->extractor->willReturn(self::ok($preview));

        $result = $this->reader()->extract($this->user, self::URL);

        self::assertTrue($result->ok);
        self::assertEquals(0, $this->countRows());
        $page = $this->requirePage(self::URL);
        self::assertSame(self::URL, $page->getUrl());
        self::assertSame('Fresh', $page->getTitle());
        self::assertSame(FeedLanguage::French, $page->getLanguage());
        self::assertEquals(new \DateTimeImmutable(self::OPENED_AT), $page->getOpenedAt());
        self::assertSame($this->user->requireId(), $page->getUser()->requireId());
    }

    public function testOpeningTwiceKeepsOnePageAndUpdatesIt(): void
    {
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));
        $this->reader()->extract($this->user, self::URL);
        $this->extractor->willReturn(self::ok(self::preview('Fresher', FeedLanguage::French)));
        $this->clock->modify('+3 days');

        $this->reader()->extract($this->user, self::URL);

        self::assertEquals(1, $this->countPages());
        $page = $this->requirePage(self::URL);
        self::assertSame('Fresher', $page->getTitle());
        self::assertSame(FeedLanguage::French, $page->getLanguage());
        self::assertEquals(new \DateTimeImmutable(self::OPENED_AT)->modify('+3 days'), $page->getOpenedAt());
    }

    public function testAStoredPageIsUpdatedAlthoughACardHasItsAddressNow(): void
    {
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));
        $this->reader()->extract($this->user, self::URL);
        $this->storeRow(null);
        $this->clock->modify('+3 days');

        $this->reader()->extract($this->user, self::URL);

        self::assertSame('Fresh', $this->storedRow()->preview()->title);
        self::assertEquals(
            new \DateTimeImmutable(self::OPENED_AT)->modify('+3 days'),
            $this->requirePage(self::URL)->getOpenedAt(),
        );
    }

    public function testAnotherUsersPageDoesNotMakeACardAPage(): void
    {
        OpenedPages::store(
            $this->entityManager,
            $this->user('other-link-reader@example.com'),
            self::URL,
            new \DateTimeImmutable(self::OPENED_AT),
        );
        $this->storeRow(null);
        $this->extractor->willReturn(self::ok(self::preview('Fresh', null)));

        $this->reader()->extract($this->user, self::URL);

        self::assertEquals(1, $this->countPages());
    }

    public function testAFailedExtractionStoresNoPage(): void
    {
        $this->extractor->willReturn(ExtractionResultModel::failed(self::URL, ExtractionFailure::Fetch, 'HTTP 403'));

        $this->reader()->extract($this->user, self::URL);

        self::assertEquals(0, $this->countPages());
    }

    public function testAPlayerPageStoresNoPage(): void
    {
        $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));

        self::assertTrue($this->reader()->extract($this->user, self::WATCH)->ok);
        self::assertEquals(0, $this->countPages());
        self::assertEquals(0, $this->countRows());
    }

    public function testAPageWithoutATitleIsStoredUnderItsSite(): void
    {
        $this->extractor->willReturn(self::ok(self::preview('  ', FeedLanguage::French)));

        $this->reader()->extract($this->user, self::URL);

        self::assertSame('Example', $this->requirePage(self::URL)->getTitle());
    }

    public function testTheRowsUrlIsKept(): void
    {
        $this->storeRow(null);
        $preview = new PagePreviewModel('https://landing.example/b', 'Fresh', null, null, 'Landing', null);
        $this->extractor->willReturn(self::ok($preview));

        $this->reader()->extract($this->user, self::URL);

        self::assertSame(self::URL, $this->storedRow()->preview()->url);
        self::assertSame('Landing', $this->storedRow()->preview()->siteName);
    }

    public function testAPlayerPageOpensAsItsPlayerWithTheCardsText(): void
    {
        $this->storePlayerRow();
        $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));

        $result = $this->reader()->extract($this->user, self::WATCH);

        self::assertTrue($result->ok);
        self::assertSame(self::WATCH, $result->url);
        self::assertSame('A talk', $result->title);
        self::assertSame('YouTube', $result->siteName);
        self::assertSame(self::PLAYER_LINK . '<p>Said &lt;first&gt; &amp; more</p>', $result->contentHtml);
        self::assertSame('Said <first> & more', $result->excerpt);
        self::assertSame('https://i.ytimg.com/vi/Xic3faS00Qs/hqdefault.jpg', $result->preview?->imageUrl);
        self::assertSame('A talk', $result->preview->title);
        self::assertSame('YouTube', $result->preview->siteName);
    }

    public function testAPlayerPageWithoutARowIsTitledByItsProvider(): void
    {
        $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));

        $result = $this->reader()->extract($this->user, self::WATCH);

        self::assertSame('Watch on YouTube', $result->title);
        self::assertSame(self::PLAYER_LINK, $result->contentHtml);
        self::assertSame('youtube.com', $result->siteName);
        self::assertSame('youtube.com', $result->preview?->siteName);
        self::assertSame(0, $this->countRows());
    }

    public function testAVideoShowsWhatYouTubeTellsAboutIt(): void
    {
        $this->storePlayerRow();
        $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));
        $publishedAt = new \DateTimeImmutable('2025-09-23 08:30:09');
        $this->providerDetails = new CountingSource(new EmbedDescriptionModel(
            'Tikka Masala',
            344,
            "For 4 & more\n\nhttps://example.com/recipe",
            null,
            'Spice Eats',
            $publishedAt,
        ));

        $result = $this->reader()->extract($this->user, self::WATCH);

        self::assertSame('Tikka Masala', $result->title);
        self::assertSame('Spice Eats', $result->siteName);
        self::assertSame($publishedAt, $result->publishedAt);
        self::assertSame("For 4 & more\n\nhttps://example.com/recipe", $result->excerpt);
        self::assertStringStartsWith(self::PLAYER_LINK . '<p>For 4 &amp; more</p>', (string) $result->contentHtml);
        self::assertStringContainsString('href="https://example.com/recipe"', (string) $result->contentHtml);
    }

    public function testATrackShowsWhatItsProviderTellsWithItsArtwork(): void
    {
        $player = 'https://w.soundcloud.com/player/?url=https%3A%2F%2Fapi.soundcloud.com%2Ftracks%2F42';
        $this->extractor->willReturn(ExtractionResultModel::failed($player, ExtractionFailure::PlayerPage));
        $artwork = 'https://i1.sndcdn.com/artworks-42.jpg';
        $this->providerDetails = new CountingSource(new EmbedDescriptionModel('A mix', null, 'Two hours', $artwork));

        $result = $this->reader()->extract($this->user, $player);

        self::assertSame('A mix', $result->title);
        self::assertSame('Two hours', $result->excerpt);
        self::assertSame($artwork, $result->preview?->imageUrl);
    }

    public function testAVideoYouTubeTellsLittleAboutKeepsTheCardsText(): void
    {
        $this->storePlayerRow();
        $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));
        $this->providerDetails = CountingSource::describing(' ');

        $result = $this->reader()->extract($this->user, self::WATCH);

        self::assertSame('A talk', $result->title);
        self::assertSame('YouTube', $result->siteName);
        self::assertSame('Said <first> & more', $result->excerpt);
        self::assertNull($result->publishedAt);
    }

    public function testAPlayerPageLeavesItsRowAlone(): void
    {
        $this->storePlayerRow();
        $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));

        $this->reader()->extract($this->user, self::WATCH);

        self::assertEquals(
            new LinkCardContent(self::WATCH, 'A talk', 'Said <first> & more', null, 'YouTube'),
            $this->storedRow(self::WATCH)->preview(),
        );
    }

    public function testABlankCardIsNotShownAroundAPlayerPage(): void
    {
        $this->storePlayerRow('  ', '  ');
        $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));

        $result = $this->reader()->extract($this->user, self::WATCH);

        self::assertSame('Watch on YouTube', $result->title);
        self::assertSame(self::PLAYER_LINK, $result->contentHtml);
        self::assertNull($result->excerpt);
    }

    public function testAPlayerPageNoProviderPlaysStaysFailed(): void
    {
        $failed = ExtractionResultModel::failed(self::URL, ExtractionFailure::PlayerPage);
        $this->extractor->willReturn($failed);

        self::assertSame($failed, $this->reader()->extract($this->user, self::URL));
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

    private function requirePage(string $url): OpenedPage
    {
        $this->entityManager->clear();
        $page = OpenedPages::repository($this->entityManager)->findForUser($this->user, $url);
        self::assertInstanceOf(OpenedPage::class, $page);

        return $page;
    }

    private function countPages(): mixed
    {
        return $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM opened_page');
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
        $previewLanguage = new PreviewLanguage(
            new LanguageGuess(new LanguageDetectionFactory()->createForFeedLanguages()),
        );
        $source = fn (): EmbedDetailsSourceInterface => $this->providerDetails;

        return new LinkArticleReader(
            $this->extractor,
            PostEnrichers::sharedLinkWriter($this->entityManager),
            new OpenedPagesService(
                OpenedPages::repository($this->entityManager),
                $previewLanguage,
                new NaiveUtcClock($this->clock),
            ),
            new PageSiteIcon(),
            $previewLanguage,
            $this->entityManager,
            new PlayerArticles(
                new EmbedProviders([new YouTubeEmbedProvider(), new SoundCloudEmbedProvider()]),
                new MediaMarkup(),
                new EntrySanitizer(new TrailingBlankRemover()),
                PostEnrichers::sharedLinkWriter($this->entityManager),
                new EmbedDetails(
                    new EmbedDetailsCache(new ArrayAdapter()),
                    new ServiceLocator([
                        ChapteredEmbed::YouTube->value => $source,
                        ChapteredEmbed::SoundCloud->value => $source,
                    ]),
                ),
            ),
        );
    }
}
