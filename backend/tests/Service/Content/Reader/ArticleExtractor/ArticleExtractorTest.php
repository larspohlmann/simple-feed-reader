<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\Reader\ArticleExtractor;

use App\Entity\Entry;
use App\Entity\EntryMedium;
use App\Entity\Feed;
use App\Service\Content\ArticleSite\SiteIcon\PageSiteIcon;
use App\Service\Content\Reader\ArticleContentGate;
use App\Service\Content\Reader\ArticleExtractor\ArticleExtractor;
use App\Service\Content\Reader\ArticlePageReader;
use App\Service\Content\Reader\ArticleReadability;
use App\Service\Content\Reader\FetchedPageNormalizer;
use App\Service\Content\Reader\HtmlPageFetcher;
use App\Service\Content\Reader\Media\AudioClipFacts;
use App\Service\Content\Reader\Media\BodyMediaResolver;
use App\Service\Content\Reader\Media\DurableMediaUrl;
use App\Service\Content\Reader\Media\EmbedProvider\BrightcoveEmbedProvider;
use App\Service\Content\Reader\Media\EmbedProvider\DailymotionEmbedProvider;
use App\Service\Content\Reader\Media\EmbedProvider\SpotifyEmbedProvider;
use App\Service\Content\Reader\Media\EmbedProvider\VimeoEmbedProvider;
use App\Service\Content\Reader\Media\EmbedProvider\YouTubeEmbedProvider;
use App\Service\Content\Reader\Media\EmbedProviders;
use App\Service\Content\Reader\Media\MediaCandidateSource\AttributeMediaSource;
use App\Service\Content\Reader\Media\MediaCandidateSource\JsonLdMediaSource;
use App\Service\Content\Reader\Media\MediaCandidateSource\PageEmbedSource;
use App\Service\Content\Reader\Media\MediaCandidateSource\ScriptEmbedSource;
use App\Service\Content\Reader\Media\MediaCandidateSource\SemanticMediaSource;
use App\Service\Content\Reader\Media\MediaCandidateSource\YouTubeIdAttributeSource;
use App\Service\Content\Reader\Media\MediaLanding;
use App\Service\Content\Reader\Media\MediaRelevance;
use App\Service\Content\Reader\Media\MediaUrlKind;
use App\Service\Content\Reader\Media\NarrationSignals;
use App\Service\Content\Reader\Media\PageFurniture;
use App\Service\Content\Reader\Media\PageMediaScanner;
use App\Service\Content\Reader\Media\PlayerPoster;
use App\Service\Content\Reader\Media\Sibling\NearbyPoster;
use App\Service\Content\Reader\Media\Sibling\SiblingIdRule;
use App\Service\Content\Reader\Media\Sibling\SiblingMediaExtender;
use App\Service\Content\Reader\Media\StreamLocationResolver;
use App\Service\Content\Reader\Media\Teaser\TeaserPlayerScanner;
use App\Service\Content\Reader\MetaRefreshTarget;
use App\Service\Content\Reader\Model\EntryHintsModel;
use App\Service\Content\Reader\Model\ExtractionFailure;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\Model\FeedMediaModel;
use App\Service\Content\Reader\Paywall\MembershipCheckout;
use App\Service\Content\Reader\Paywall\OutsideFurniture;
use App\Service\Content\Reader\Paywall\PaywallBlocks;
use App\Service\Content\Reader\Paywall\PaywallSignals;
use App\Service\Content\Reader\PublicationDate;
use App\Service\Content\Reader\ReaderBodyCleaner;
use App\Service\Content\Reader\RelatedTeaserGridRemover;
use App\Service\Content\Reader\Slideshow\SlideCaptionResolver;
use App\Service\Content\Reader\Slideshow\SlideImageResolver;
use App\Service\Content\Reader\Slideshow\SlideshowRecognizer\MarkupCarouselRecognizer;
use App\Service\Content\Reader\Slideshow\SlideshowRecognizer\TagesschauCarouselRecognizer;
use App\Service\Content\Reader\Slideshow\SlideshowScanner;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Sanitize\TrailingBlankRemover;
use App\Service\Outbound\Fetch\DnsResolver\DnsResolverInterface;
use App\Service\Outbound\Fetch\IpValidator;
use App\Service\Outbound\Fetch\UrlGuard;
use App\Tests\Service\Content\Reader\FetchedPageNormalizerTest;
use App\Tests\Service\Content\Reader\ReaderBodyCleanerTest;
use App\Tests\Support\FetchWiring;
use App\Tests\Support\NoEgressProxy;
use App\Tests\Support\ReadsFixtures;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ArticleExtractorTest extends TestCase
{
    use NoEgressProxy;
    use ReadsFixtures;

    private const string WINDOWS_1252_SENTENCE = 'Café crème für señor Müller — “quoted” ½ ©.';

    /**
     * @param callable|iterable<MockResponse> $responses
     * @param array<string, list<string>>     $dnsMap
     */
    private function extractor(
        callable|iterable $responses,
        array $dnsMap = ['site.test' => ['93.184.216.34']],
        ?SlideshowScanner $slideshowScanner = null,
    ): ArticleExtractor {
        $resolver = new class ($dnsMap) implements DnsResolverInterface {
            /** @param array<string, list<string>> $map */
            public function __construct(private readonly array $map)
            {
            }

            public function resolve(string $hostname): array
            {
                return $this->map[$hostname] ?? [];
            }
        };

        $redirects = FetchWiring::redirectFollower(
            new MockHttpClient($responses),
            $this->noEgressProxy(),
            new UrlGuard($resolver, new IpValidator()),
        );
        $landing = new MediaLanding($redirects, 'TestAgent/1.0');

        return new ArticleExtractor(
            new HtmlPageFetcher(
                FetchWiring::pageLanding($redirects),
                new MetaRefreshTarget(),
            ),
            new ArticlePageReader(
                new FetchedPageNormalizer(FetchedPageNormalizerTest::repairs()),
                $this->mediaScanner(),
                $slideshowScanner ?? new SlideshowScanner([]),
                new TeaserPlayerScanner($this->urlKind(), new PageFurniture(), new PlayerPoster()),
                self::paywallSignals(),
                self::publicationDate(),
            ),
            $this->bodyCleaner(),
            new EntrySanitizer(new TrailingBlankRemover()),
            new BodyMediaResolver(
                new StreamLocationResolver($landing, $this->urlKind()),
                new SiblingMediaExtender(new SiblingIdRule(new NearbyPoster()), $landing, $this->urlKind()),
            ),
            $this->articleReadability(),
            new ArticleContentGate(),
            new PageSiteIcon(),
        );
    }

    private static function publicationDate(): PublicationDate
    {
        return new PublicationDate(new MockClock('2026-12-18 12:00:00', 'UTC'));
    }

    private static function paywallSignals(): PaywallSignals
    {
        $outsideFurniture = new OutsideFurniture(new PageFurniture());

        return new PaywallSignals(new PaywallBlocks($outsideFurniture), new MembershipCheckout($outsideFurniture));
    }

    private function bodyCleaner(): ReaderBodyCleaner
    {
        return new ReaderBodyCleaner(ReaderBodyCleanerTest::steps($this->providers()));
    }

    private function mediaScanner(): PageMediaScanner
    {
        $urlKind = $this->urlKind();
        $providers = $this->providers();

        return new PageMediaScanner([
            new JsonLdMediaSource($urlKind, $providers, new PageFurniture()),
            new PageEmbedSource($providers, new PageFurniture()),
            new AttributeMediaSource(
                $urlKind,
                new MediaRelevance(),
                new PageFurniture(),
                new NarrationSignals(),
                new PlayerPoster(),
                new AudioClipFacts(),
            ),
            new YouTubeIdAttributeSource($providers, new PageFurniture()),
            new SemanticMediaSource($urlKind, new PageFurniture(), new NarrationSignals()),
            new ScriptEmbedSource($providers, new PageFurniture()),
        ]);
    }

    private function urlKind(): MediaUrlKind
    {
        return new MediaUrlKind(new DurableMediaUrl(), $this->providers());
    }

    private function articleReadability(): ArticleReadability
    {
        return new ArticleReadability(
            new FetchedPageNormalizer(FetchedPageNormalizerTest::repairs()),
            new RelatedTeaserGridRemover(),
            $this->providers(),
            new ArticleContentGate(),
        );
    }

    private function providers(): EmbedProviders
    {
        return new EmbedProviders([
            new YouTubeEmbedProvider(),
            new BrightcoveEmbedProvider(),
            new VimeoEmbedProvider(),
            new SpotifyEmbedProvider(),
            new DailymotionEmbedProvider(),
        ]);
    }

    public function testExtractsAndAbsolutisesImages(): void
    {
        $html = $this->fixture('reader/article.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        self::assertStringContainsString('Real Headline', (string) $result->title);
        self::assertStringContainsString('substantial paragraph', (string) $result->contentHtml);
        self::assertStringContainsString('https://site.test/img/photo.jpg', (string) $result->contentHtml);
        self::assertStringNotContainsString('About', (string) $result->contentHtml);
        self::assertFalse($result->paywalled);
    }

    public function testAnOkResultCarriesTheDateThePageStates(): void
    {
        $ldJson = '<script type="application/ld+json">{"@context":"https://schema.org","@type":"NewsArticle",'
            . '"datePublished":"2024-03-05T10:00:00+01:00"}</script>';
        $html = str_replace('</head>', $ldJson . '</head>', $this->fixture('reader/article.html'));
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        $expected = new \DateTimeImmutable('2024-03-05 09:00:00', new \DateTimeZone('UTC'));
        self::assertEquals($expected, $result->publishedAt);
    }

    public function testAPageStatingNoDateCarriesNone(): void
    {
        $extractor = $this->extractor([new MockResponse($this->fixture('reader/article.html'), ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        self::assertNull($result->publishedAt);
    }

    public function testReturnsTheDeclaredSiteIcon(): void
    {
        $html = str_replace(
            '<title>',
            '<link rel="icon" href="/fav.png"><title>',
            $this->fixture('reader/article.html'),
        );
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        self::assertSame('https://site.test/fav.png', $extractor->extract('https://site.test/post')->preview?->iconUrl);
    }

    public function testPageWithoutIconFallsBackToFaviconIco(): void
    {
        $html = $this->fixture('reader/article.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertSame('https://site.test/favicon.ico', $result->preview?->iconUrl);
    }

    public function testKeepsTheLineBreaksOfAPastedTracklist(): void
    {
        $html = $this->fixture('reader/soundcloud-track-noscript.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/artist/track');

        self::assertTrue($result->ok);
        self::assertMatchesRegularExpression(
            '~Tracklist:<br\s*/?>\s*1\. Artist - One 00:00<br\s*/?>\s*2\. Artist - Two 06:26<br\s*/?>\s*'
            . '3\. Artist - Three 12:40<br\s*/?>\s*4\. Artist - Four 19:03</p>~',
            (string) $result->contentHtml,
        );
        self::assertMatchesRegularExpression(
            '~without skipping around\.<br\s*/?><br\s*/?>\s*Tracklist:~',
            (string) $result->contentHtml,
        );
    }

    /**
     * Readability's built-in keep-list has no Spotify or Dailymotion, so it would strip those frames; the keep-regex
     * generated from the embed providers holds them in the body, where the rewriter turns each into an embed link.
     */
    public function testKeepsInBodyProviderEmbedsReadabilityWouldStrip(): void
    {
        $prose = str_repeat('This is a substantial paragraph of real article text past the length gate. ', 4);
        $html = '<html><head><title>Playlist Roundup</title></head><body><article>'
            . '<h1>Playlist Roundup</h1><p>' . $prose . '</p>'
            . '<div><iframe src="https://www.youtube.com/embed/M1j_uRqKMKI?si=x"></iframe></div>'
            . '<p>' . $prose . '</p>'
            . '<div><iframe src="https://open.spotify.com/embed/playlist/27uRYdAHvcKADidfnR8BN4"></iframe></div>'
            . '<p>' . $prose . '</p>'
            . '<div><iframe src="https://www.dailymotion.com/embed/video/x7tgad0"></iframe></div>'
            . '</article></body></html>';
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $contentHtml = (string) $extractor->extract('https://site.test/post')->contentHtml;

        self::assertStringContainsString('youtube-nocookie.com/embed/M1j_uRqKMKI', $contentHtml);
        self::assertStringContainsString('open.spotify.com/embed/playlist/27uRYdAHvcKADidfnR8BN4', $contentHtml);
        self::assertStringContainsString('dailymotion.com/embed/video/x7tgad0', $contentHtml);
    }

    public function testDropsTheRelatedTeaserGridButKeepsTheStoryAndLeadImage(): void
    {
        // A "Mehr zum Thema" grid of headline-linked thumbnails: readability keeps the images but strips the
        // links, leaving orphan thumbnails at the tail. The grid goes, the lead image stays.
        $html = $this->fixture('reader/related-teaser-grid.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');
        $contentHtml = (string) $result->contentHtml;

        self::assertTrue($result->ok);
        self::assertStringContainsString('sieben Jahren Haft', $contentHtml);
        self::assertStringContainsString('prozess-992', $contentHtml);
        self::assertStringNotContainsString('prozessdrogenurteil-100', $contentHtml);
        self::assertStringNotContainsString('kokain510', $contentHtml);
        self::assertStringNotContainsString('kokainurteil-100', $contentHtml);
    }

    public function testDropsTheTeaserGridBesideASlideshowWhoseCarouselCarriesNoSignature(): void
    {
        $page = $this->fixture('reader/related-teaser-grid.html');
        $carousel = $this->fixture('Slideshow/tagesschau-carousel.html');
        $unsignedCarousel = (string) preg_replace('/ class="v-instance [^"]*"/', '', $carousel);
        $html = str_replace('</body>', strip_tags($unsignedCarousel, '<div>') . '</body>', $page);
        $extractor = $this->extractor(
            [new MockResponse($html, ['http_code' => 200])],
            slideshowScanner: new SlideshowScanner([new TagesschauCarouselRecognizer()]),
        );

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        self::assertStringContainsString('sieben Jahren Haft', (string) $result->contentHtml);
        self::assertStringNotContainsString('kokainurteil-100', (string) $result->contentHtml);
    }

    public function testStampsFeedDeclaredDimensionsOnAMatchingBodyImage(): void
    {
        $html = $this->fixture('reader/article.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);
        $entry = new Entry(
            new Feed('https://site.test/feed.xml'),
            'g1',
            'https://site.test/post',
            'Post',
            new \DateTimeImmutable('2026-09-07T10:00:00Z'),
            new \DateTimeImmutable('2026-09-07T10:00:00Z'),
        );
        $entry->setMedia([new EntryMedium('https://site.test/img/photo.jpg', 'image', 1600, 900)], []);

        $hints = new EntryHintsModel(feedMedia: FeedMediaModel::fromEntry($entry));
        $result = $extractor->extract('https://site.test/post', $hints);

        self::assertStringContainsString('width="1600"', (string) $result->contentHtml);
        self::assertStringContainsString('height="900"', (string) $result->contentHtml);
    }

    public function testKeepsOneMarkedNarrationPlayerAndDropsTheDeadOne(): void
    {
        // The page's own <audio> names its file only in data-src, which the sanitizer strips, so it must not
        // survive as a dead control. The one player that reaches the reader is the recovered, marked one.
        $html = $this->fixture('reader/article-narration-zeit.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');
        $contentHtml = (string) $result->contentHtml;

        self::assertTrue($result->ok);
        self::assertSame(1, substr_count($contentHtml, '<audio'));
        self::assertStringContainsString('class="reader-narration"', $contentHtml);
        self::assertStringNotContainsString('Ihr Browser unterstützt', $contentHtml);
    }

    public function testKeepsTheHeroAboveATopPlacedNarrationPlayer(): void
    {
        // A narration audio player is top-placed, but it is not a picture, so the page hero is still restored,
        // above the compact player.
        $html = $this->fixture('reader/article-narration-with-hero-zeit.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');
        $contentHtml = (string) $result->contentHtml;

        self::assertTrue($result->ok);
        self::assertStringContainsString('img.zeit.de/zeit-magazin/2026/38/hundert-jahre-zukunft', $contentHtml);
        self::assertSame(1, substr_count($contentHtml, '<audio'));
        self::assertStringContainsString('class="reader-narration"', $contentHtml);
        self::assertLessThan(strpos($contentHtml, '<audio'), strpos($contentHtml, '<img'));
    }

    public function testDropsASilentTextToSpeechWidgetButKeepsTheArticle(): void
    {
        // A script-driven text-to-speech widget with no <audio>: the reader has no player to attach, so the
        // whole widget is chrome, and the lead figure and prose beside it stay.
        $html = $this->fixture('reader/article-tts-widget-cbc.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');
        $contentHtml = (string) $result->contentHtml;

        self::assertTrue($result->ok);
        self::assertStringNotContainsString('texttospeech.svg', $contentHtml);
        self::assertStringNotContainsString('Listen to this article', $contentHtml);
        self::assertStringNotContainsString('AI-based technology', $contentHtml);
        self::assertStringContainsString('third attendee of the Burning Man festival', $contentHtml);
    }

    public function testRebuildsAPpMediaGalleryAsAReaderSlideshow(): void
    {
        // Normalisation keeps a pp-media carousel's slideshow classes because each slide holds caption text, so
        // the recogniser sees it on the raw page and the cleaner rebuilds it after readability drops the box.
        $html = $this->fixture('reader/article-slideshow-ppmedia.html');
        $extractor = $this->extractor(
            [new MockResponse($html, ['http_code' => 200])],
            slideshowScanner: new SlideshowScanner(
                [new MarkupCarouselRecognizer(new SlideImageResolver(), new SlideCaptionResolver())],
            ),
        );

        $result = $extractor->extract('https://site.test/post');
        $content = (string) $result->contentHtml;

        self::assertTrue($result->ok);
        self::assertStringContainsString('reader-slideshow', $content);
        self::assertStringContainsString('Ein roter Lieferwagen passiert die Baustelle.', $content);
        // The publisher's original carousel is removed, so each photo appears once
        // (normalisation promotes the <source> rendition over the small <img>).
        self::assertStringNotContainsString('pp-media--gallery', $content);
        self::assertSame(1, substr_count($content, 'site.test/a-large.webp'));
        self::assertSame(1, substr_count($content, 'site.test/b.jpg'));
    }

    public function testDropsTeaserCarouselsThatAreRowsOfIdenticalPlaceholderImages(): void
    {
        // Teaser carousels after the author bio whose every slide carries the same placeholder src resolve to one
        // image and must not become a slideshow.
        $html = $this->fixture('reader/article-toi-placeholder-carousel.html');
        $extractor = $this->extractor(
            [new MockResponse($html, ['http_code' => 200])],
            slideshowScanner: new SlideshowScanner(
                [new MarkupCarouselRecognizer(new SlideImageResolver(), new SlideCaptionResolver())],
            ),
        );

        $result = $extractor->extract('https://site.test/post');
        $content = (string) $result->contentHtml;

        self::assertTrue($result->ok);
        self::assertStringContainsString('California tea importer spent 53 years', $content);
        self::assertStringNotContainsString('reader-slideshow', $content);
        self::assertStringNotContainsString('static.toiimg.com/photo/83033472.cms', $content);
    }

    public function testRestoresLazyLoadedImagesInsteadOfLeavingEmptyFrames(): void
    {
        $html = $this->fixture('reader/article-lazy-images.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        // The lazy source is promoted, absolutised, and survives the sanitizer —
        // the blank placeholder never reaches the client.
        self::assertStringContainsString(
            '<img src="https://site.test/img/photo.jpg"',
            (string) $result->contentHtml,
        );
        self::assertStringNotContainsString('data:image', (string) $result->contentHtml);
    }

    public function testCarriesPictureVersionsResolvedAgainstThePage(): void
    {
        $content = (string) $this->extractFixture('article-picture-versions.html')->contentHtml;

        self::assertStringContainsString(
            'data-srcset="https://site.test/img/a-400.jpg 400w, https://site.test/img/a-800.webp 800w, '
            . 'https://site.test/img/a-1600.webp 1600w"',
            $content,
        );
        self::assertStringNotContainsString(' srcset=', $content);
    }

    public function testALazyClassImageKeepsTheSrcTheRepairsSettled(): void
    {
        $content = (string) $this->extractFixture('article-picture-versions.html')->contentHtml;

        self::assertStringContainsString('src="https://site.test/img/b.jpg"', $content);
        self::assertStringContainsString('data-srcset="https://site.test/img/b-1200.jpg 1200w"', $content);
    }

    public function testRecoversAnImageStoredOnlyInsideNoscript(): void
    {
        // The real photo sits only inside <noscript>, next to a `data:` placeholder <img>; the sanitizer would
        // otherwise drop the tag with the image still inside it.
        $html = $this->fixture('reader/article-noscript-image.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        self::assertStringContainsString(
            '<img src="https://site.test/img/photo.jpg"',
            (string) $result->contentHtml,
        );
        self::assertStringNotContainsString('data:image', (string) $result->contentHtml);
        self::assertStringNotContainsString('<noscript', (string) $result->contentHtml);
    }

    public function testRestoresTheLeadIntoATextOnlyBody(): void
    {
        // readability drops the og:image (it sits outside the scored body) and the body carries no picture of
        // its own. With nothing to duplicate, the lead is restored at the top.
        $html = $this->fixture('reader/article-lead-image.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        self::assertStringContainsString('<img src="https://site.test/hero.jpg"', (string) $result->contentHtml);
    }

    public function testRestoresTheLeadInlineWithItsCaption(): void
    {
        // The dropped header figure carries a figcaption naming the photographer; the restored lead brings that
        // caption along, not just the bare image.
        $html = $this->fixture('reader/article-lead-image-caption.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');
        $content = (string) $result->contentHtml;

        self::assertTrue($result->ok);
        self::assertStringContainsString('<img src="https://site.test/hero.jpg"', $content);
        self::assertStringContainsString(
            '<figcaption>Ugreen Home Agent auf der IFA 2026 (Bild: Berti Kolbow-Lehradt / heise medien)</figcaption>',
            $content,
        );
    }

    public function testRestoresADistinctPageHeroAboveTheBodyPhoto(): void
    {
        // The og:image hero sits in the page header, a different picture from the body photo. Readability drops
        // it as chrome; the page draws it, so the lead is restored at the top.
        $html = $this->fixture('reader/article-distinct-hero.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        self::assertStringContainsString('4943526', (string) $result->contentHtml);
        self::assertStringContainsString('4943510', (string) $result->contentHtml);
        self::assertLessThan(
            strpos((string) $result->contentHtml, '4943526'),
            strpos((string) $result->contentHtml, '4943510'),
            'the restored hero must lead the body photo',
        );
    }

    public function testStripsDangerousMarkup(): void
    {
        $body = '<html lang="en"><body><article><h1>Hi</h1>'
            . str_repeat('<p>Real readable body content that scores well past the character threshold. </p>', 12)
            . '<script>alert(1)</script></article></body></html>';
        $extractor = $this->extractor([new MockResponse($body, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        self::assertStringNotContainsString('<script', (string) $result->contentHtml);
    }

    public function testFetchFailureMapsToFetchReason(): void
    {
        $resolver = new class implements DnsResolverInterface {
            public function resolve(string $hostname): array
            {
                return [];
            }
        };
        $redirects = FetchWiring::redirectFollower(
            new MockHttpClient(),
            $this->noEgressProxy(),
            new UrlGuard($resolver, new IpValidator()),
        );
        $landing = new MediaLanding($redirects, 'TestAgent/1.0');
        $extractor = new ArticleExtractor(
            new HtmlPageFetcher(
                FetchWiring::pageLanding($redirects),
                new MetaRefreshTarget(),
            ),
            new ArticlePageReader(
                new FetchedPageNormalizer(FetchedPageNormalizerTest::repairs()),
                $this->mediaScanner(),
                new SlideshowScanner([]),
                new TeaserPlayerScanner($this->urlKind(), new PageFurniture(), new PlayerPoster()),
                self::paywallSignals(),
                self::publicationDate(),
            ),
            $this->bodyCleaner(),
            new EntrySanitizer(new TrailingBlankRemover()),
            new BodyMediaResolver(
                new StreamLocationResolver($landing, $this->urlKind()),
                new SiblingMediaExtender(new SiblingIdRule(new NearbyPoster()), $landing, $this->urlKind()),
            ),
            $this->articleReadability(),
            new ArticleContentGate(),
            new PageSiteIcon(),
        );

        $result = $extractor->extract('http://169.254.169.254/');

        self::assertFalse($result->ok);
        self::assertSame(ExtractionFailure::Fetch, $result->reason);
    }

    public function testFetchFailureCarriesTheRealErrorMessageAsDetail(): void
    {
        $body = '<html><body><h1>Access Denied</h1><p>Your request was blocked.</p></body></html>';
        $extractor = $this->extractor([new MockResponse($body, ['http_code' => 403])]);

        $result = $extractor->extract('https://site.test/x');

        self::assertFalse($result->ok);
        self::assertSame(ExtractionFailure::Fetch, $result->reason);
        self::assertSame('HTTP 403 Forbidden — Access Denied Your request was blocked.', $result->detail);
    }

    public function testUnextractablePageMapsToReason(): void
    {
        $extractor = $this->extractor([new MockResponse('<html lang="en"><body></body></html>', ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/x');

        self::assertFalse($result->ok);
        self::assertContains($result->reason, [ExtractionFailure::Unextractable, ExtractionFailure::Empty]);
    }

    /** The extractor's own result fields, and the hint the entry passes in, survive the pipeline unmangled. */
    public function testTheFinalUrlExcerptAndByLineArePinnedAndTheEntryAuthorReachesTheBody(): void
    {
        $caption = str_repeat('Real caption prose that documents the scene in detail. ', 4);
        $html = '<html lang="en"><head><meta name="description" content="A short excerpt of the story.">'
            . '<meta name="author" content="Jana Steger"></head>'
            . '<body><article><p>Von <a href="https://example.test/jana">Jana Steger</a></p>'
            . '<figure><img src="https://example.test/photo.jpg" alt="A"><figcaption>' . $caption
            . '</figcaption></figure></article></body></html>';
        $extractor = $this->extractor([
            new MockResponse(
                '',
                ['http_code' => 301, 'response_headers' => ['location' => 'https://site.test/post-final']],
            ),
            new MockResponse($html, ['http_code' => 200]),
        ]);

        $result = $extractor->extract('https://site.test/post', new EntryHintsModel(author: 'Jana Steger'));
        $content = (string) $result->contentHtml;

        self::assertTrue($result->ok);
        self::assertSame('https://site.test/post-final', $result->url);
        self::assertSame('A short excerpt of the story.', $result->excerpt);
        self::assertSame('Jana Steger', $result->byline);
        self::assertStringNotContainsString('Jana Steger', $content);
        self::assertStringContainsString('<p>A short excerpt of the story.</p>', $content);
    }

    public function testABlankPageStopsAsUnextractable(): void
    {
        $extractor = $this->extractor([new MockResponse('   ', ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertFalse($result->ok);
        self::assertSame(ExtractionFailure::Unextractable, $result->reason);
        self::assertNull($result->detail);
    }

    /** Readability found metadata but no article body; a video elsewhere on the page does not rescue that. */
    public function testAPageWithNoArticleBodyFailsAsEmptyEvenWithMediaElsewhereOnThePage(): void
    {
        $html = '<html lang="en"><body><video src="https://example.test/clip.mp4" '
            . 'poster="https://example.test/poster.jpg" controls></video></body></html>';
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertFalse($result->ok);
        self::assertSame(ExtractionFailure::Empty, $result->reason);
    }

    /**
     * The gate exits before the media that survives it pays for network verification: the mock client answers only
     * the page request, so a stream candidate resolved before the gate would reach it for a second, unmocked request.
     */
    public function testMediaVerificationNeverRunsBeforeTheContentGate(): void
    {
        $html = '<html lang="en"><body><script type="application/ld+json">'
            . '{"@type":"VideoObject","contentUrl":"https://example.test/master.m3u8",'
            . '"thumbnailUrl":"https://example.test/poster.jpg"}'
            . '</script></body></html>';
        $verificationRequested = false;
        $responses = function (string $method, string $url) use ($html, &$verificationRequested): MockResponse {
            if (str_contains($url, 'master.m3u8')) {
                $verificationRequested = true;

                return new MockResponse('#EXTM3U', ['http_code' => 200]);
            }

            return new MockResponse($html, ['http_code' => 200]);
        };
        $extractor = $this->extractor(
            $responses,
            ['site.test' => ['93.184.216.34'], 'example.test' => ['93.184.216.35']],
        );

        $result = $extractor->extract('https://site.test/post');

        self::assertFalse($verificationRequested);
        self::assertFalse($result->ok);
        self::assertSame(ExtractionFailure::Empty, $result->reason);
    }

    public function testAnArticleTheSanitizerStripsToNothingFailsAsEmpty(): void
    {
        $prose = str_repeat('Words that make up a real paragraph of an article body here. ', 8);
        $html = '<html lang="en"><body><article><svg><text>' . $prose . '</text></svg></article></body></html>';
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        $sanitizer = new EntrySanitizer(new TrailingBlankRemover());
        self::assertNull($sanitizer->sanitize('<svg><text>' . $prose . '</text></svg>'));
        self::assertFalse($result->ok);
        self::assertSame(ExtractionFailure::Empty, $result->reason);
        self::assertSame('https://site.test/post', $result->url);
    }

    public function testStripsASemanticHeaderMasthead(): void
    {
        $html = $this->fixture('reader/article-masthead-header.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $hints = new EntryHintsModel(title: 'The Haiku Challenge', author: 'Clark Strand');
        $result = $extractor->extract('https://site.test/post', $hints);
        $content = (string) $result->contentHtml;

        self::assertStringNotContainsString('badge.png', $content);
        self::assertStringNotContainsString('Culture', $content);
        self::assertStringNotContainsString('Clark Strand', $content);
        self::assertStringNotContainsString('Sep 01, 2026', $content);
        self::assertStringNotContainsString('The Haiku Challenge', $content);
        self::assertStringContainsString('Announcing the winning poems', $content);
        self::assertStringContainsString('Illustration by Jing Li', $content);
        self::assertStringContainsString('Because cumulus clouds', $content);
    }

    /**
     * Readability demotes the page's own duplicate h1 to h2 and checks only the top candidate, so this h2 survives
     * extraction; the page <title> alone, with no entry title passed, lets the body cleaner catch and drop it.
     */
    public function testDropsTheDuplicateHeadingFromReadabilitysOwnTitleAlone(): void
    {
        $prose = str_repeat('This is a substantial paragraph of real article text past the length gate. ', 4);
        $html = '<html><head><title>Weekend Roundup</title></head><body>'
            . '<h1>Weekend Roundup</h1>'
            . '<article><h2>Weekend Roundup</h2><p>' . $prose . '</p><p>' . $prose . '</p></article>'
            . '</body></html>';
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $content = (string) $extractor->extract('https://site.test/post')->contentHtml;

        self::assertStringNotContainsString('Weekend Roundup', $content);
        self::assertStringContainsString('substantial paragraph', $content);
    }

    public function testStripsABreadcrumbSeparatorAndKickerMasthead(): void
    {
        $html = $this->fixture('reader/article-masthead-breadcrumb.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post', new EntryHintsModel(title: 'Political Balancing Act'));
        $content = (string) $result->contentHtml;

        self::assertStringNotContainsString('2026/36', $content);
        self::assertStringNotContainsString('Ausland', $content);
        self::assertStringNotContainsString('Demokratie', $content);
        self::assertStringNotContainsString('Kapitalismus', $content);
        self::assertStringNotContainsString('Political Balancing Act', $content);
        self::assertStringContainsString('Arab-Israeli party', $content);
    }

    public function testStripsAMetaToolbarThatSitsBelowAStandfirst(): void
    {
        $html = $this->fixture('reader/article-masthead-toolbar.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post', new EntryHintsModel(title: 'Shoulder to Shoulder'));
        $content = (string) $result->contentHtml;

        self::assertStringContainsString('reaffirmed its course', $content);
        self::assertStringNotContainsString('7. September 2026', $content);
        self::assertStringNotContainsString('9 min.', $content);
        self::assertStringNotContainsString('Drucken', $content);
        self::assertStringNotContainsString('Korrektur', $content);
        self::assertStringNotContainsString('mehr_artikel_icon', $content);
        self::assertStringNotContainsString('icons/expand', $content);
        self::assertStringContainsString('campaign_posters_w.webp', $content);
        self::assertStringContainsString('Photo: zVg', $content);
        self::assertStringContainsString('pro-authoritarian gathering', $content);
    }

    public function testStripsAReadingTimeAndCategoryMetaBar(): void
    {
        $html = $this->fixture('reader/article-masthead-metabar.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post', new EntryHintsModel(title: 'September Wallpapers'));
        $content = (string) $result->contentHtml;

        self::assertStringNotContainsString('11 min read', $content);
        self::assertStringNotContainsString('Wallpapers</a>', $content);
        self::assertStringContainsString('welcome the new month', $content);
        self::assertStringContainsString('fifteen years', $content);
    }

    public function testKeepsHeadingsAndImagesOnBlockComponentPages(): void
    {
        $html = $this->fixture('reader/article-block-components.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post', new EntryHintsModel(title: 'Block Component Headline'));

        self::assertTrue($result->ok);
        // Subheadings and the figure survive the wrapper-chain layout.
        self::assertStringContainsString('First Section', (string) $result->contentHtml);
        self::assertStringContainsString('Second Section', (string) $result->contentHtml);
        self::assertStringContainsString('<img', (string) $result->contentHtml);
        // The body headline duplicates the entry title, so it is dropped …
        self::assertStringNotContainsString('Block Component Headline', (string) $result->contentHtml);
        // … and screen-reader-only labels never reach the client.
        self::assertStringNotContainsString('Image source,', (string) $result->contentHtml);
        self::assertStringContainsString('A caption line', (string) $result->contentHtml);
    }

    public function testKeepsTheArticleWhenCollapsingWouldElevatePublisherChrome(): void
    {
        // On this page the wrapper-chain collapse flips readability's winner to the promo banner; dual extraction
        // keeps the richer, article result.
        $html = $this->fixture('reader/article-shopify-promo.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        self::assertStringContainsString('Hand aufs Herz', (string) $result->contentHtml);
        self::assertStringNotContainsString('DU MAGST DEN ANKERHERZ BLOG', (string) $result->contentHtml);
    }

    public function testExtractsAPageThatNeedsNoWrapperCollapse(): void
    {
        // article.html has no single-child <div> chain, so the collapsed
        // candidate equals the conservative one and only one parse runs.
        $html = $this->fixture('reader/article.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        self::assertStringContainsString('First substantial paragraph', (string) $result->contentHtml);
    }

    public function testStripsTheShariffBarFromTheExtractedArticle(): void
    {
        // A Shariff share bar leads the body ("teilen … merken"); it must not reach the extracted HTML, while the
        // article text does.
        $html = $this->fixture('reader/hanfjournal-shariff.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/cannafair');

        self::assertTrue($result->ok);
        self::assertStringNotContainsString('teilen', (string) $result->contentHtml);
        self::assertStringNotContainsString('merken', (string) $result->contentHtml);
        self::assertStringContainsString('Cannafair', (string) $result->contentHtml);
    }

    public function testTrimsATrailingNewsletterPromptFromTheExtractedArticle(): void
    {
        // A "related posts" grid would not test the trimmer: readability's own regexes already drop "related" and
        // link-heavy divs. "newsletter" matches neither, and the block has no links, so only the trimmer's
        // fingerprint plus heading phrase removes this tail.
        $prose = str_repeat('Ein langer echter Absatz mit Fliesstext. ', 8);
        $body = '<article><div class="entry-content">'
            . '<p>' . $prose . '</p><p>' . $prose . '</p><p>' . $prose . '</p>'
            . '<div class="newsletter"><h3>Jetzt anmelden</h3>'
            . '<p>Melde dich für unseren Newsletter an, um nichts zu verpassen.</p></div>'
            . '</div></article>';
        $html = '<!doctype html><html lang="de"><head><title>T</title></head><body>' . $body . '</body></html>';
        $extractor = $this->extractor([new MockResponse($html, [
            'response_headers' => ['content-type' => 'text/html; charset=utf-8'],
        ])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        self::assertStringNotContainsString('Jetzt anmelden', (string) $result->contentHtml);
        self::assertStringNotContainsString('unseren Newsletter', (string) $result->contentHtml);
        self::assertStringContainsString('Fliesstext', (string) $result->contentHtml);
    }

    /**
     * On a public-radio page the audio IS the article: the prose extracts to a
     * duration line and a few teaser links, under the length gate. Media found
     * on the page is enough to call it an article.
     */
    public function testAMediaCandidateSatisfiesTheLengthGate(): void
    {
        $html = '<html><head><title>Bildung</title></head><body><article>'
            . '<div data-audio-src="https://ondemand-mp3.dradio.de/file/dradio/2026/08/bildung.mp3"></div>'
            . '<p>85:29 Minuten. Ein kurzer Teasertext.</p>'
            . '</article></body></html>';
        $extractor = $this->extractor(
            [new MockResponse($html, ['http_code' => 200])],
            ['www.deutschlandfunkkultur.de' => ['93.184.216.34']],
        );

        $result = $extractor->extract('https://www.deutschlandfunkkultur.de/bildung-100.html');

        self::assertTrue($result->ok);
        self::assertStringContainsString('bildung.mp3', (string) $result->contentHtml);
    }

    /**
     * Readability drops the inline video block because its only text is a link, so the body keeps no trace of where
     * the player was. The paragraph before it survives, and that is where the player belongs.
     */
    public function testRestoresAnInlineVideoAfterTheParagraphItFollowed(): void
    {
        $html = $this->fixture('reader/article-inline-video.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post', new EntryHintsModel(title: 'Inline video headline'));

        $body = (string) $result->contentHtml;
        self::assertTrue($result->ok);
        self::assertSame(1, substr_count($body, '<video'));
        self::assertStringContainsString('TV-20260831-2220-5800.webxxl.h264.mp4', $body);
        self::assertGreaterThan(strpos($body, 'Der dritte Absatz'), strpos($body, '<video'), 'after its paragraph');
        self::assertLessThan(strpos($body, 'Der vierte Absatz'), strpos($body, '<video'), 'before the next one');
    }

    public function testAPageVideoYieldsToThePlayerTheBodyAlreadyCarries(): void
    {
        $body = (string) $this->extractFixture('media/jsonld-master-beside-body-video.html')->contentHtml;

        self::assertSame(1, substr_count($body, '<video'));
        self::assertStringContainsString('the_story_social_16x9.mp4', $body);
        self::assertStringNotContainsString('.mov', $body);
    }

    public function testFlagsAPaywalledArticleDeclaredInJsonLd(): void
    {
        $result = $this->extractFixture('article-paywalled-jsonld-boolean.html');

        self::assertTrue($result->ok);
        self::assertTrue($result->paywalled);
        self::assertStringContainsString('First substantial paragraph', (string) $result->contentHtml);
    }

    public function testTrustsAPremiumDeclarationEvenWithoutAGatedBlock(): void
    {
        // The fixture declares the article premium (string "False") yet serves the full body with no gated block.
        // The declaration is trusted, and the reader shows the banner.
        $result = $this->extractFixture('article-paywalled-jsonld-string.html');

        self::assertTrue($result->ok);
        self::assertTrue($result->paywalled);
    }

    public function testFlagsAPaywallBlockBelowTheExtractedPreview(): void
    {
        $result = $this->extractFixture('article-paywalled-dom-block.html');

        self::assertTrue($result->ok);
        self::assertTrue($result->paywalled);
        self::assertStringContainsString('Second substantial paragraph', (string) $result->contentHtml);
    }

    public function testFlagsAMemberfulGatedArticleWithNoDeclarationOrGateClass(): void
    {
        // The JSON-LD @graph declares no isAccessibleForFree and the gate is a generic `<div class="join">`: the
        // Memberful checkout link below the free intro carries the verdict.
        $result = $this->extractFixture('article-paywalled-memberful.html');

        self::assertTrue($result->ok);
        self::assertTrue($result->paywalled);
        self::assertStringContainsString('Second substantial paragraph', (string) $result->contentHtml);
    }

    public function testTrustsThePremiumDeclarationOnAZeitFadedArticle(): void
    {
        // The fade class is not read: the premium declaration alone carries the verdict.
        $result = $this->extractFixture('article-paywalled-faded-paragraph.html');

        self::assertTrue($result->ok);
        self::assertTrue($result->paywalled);
    }

    public function testDoesNotFlagAFreePostWithoutAPaywallBlock(): void
    {
        $result = $this->extractFixture('article-free-substack.html');

        self::assertTrue($result->ok);
        self::assertFalse($result->paywalled);
    }

    public function testKeepsSubstackCaseHeadingsAndTheirSeparators(): void
    {
        // Substack marks each section heading `header-anchor-post` and wraps each
        // break as <div><hr></div>. Readability drops the headings by the "header"
        // token and the rules as empty wrappers; the repair pipeline keeps both.
        $body = (string) $this->extractFixture('article-substack-case-headings.html')->contentHtml;

        self::assertStringContainsString('<h2><strong>Natasha Lechner, 39, Australia, 2019</strong></h2>', $body);
        self::assertStringContainsString('<h2><strong>Jarrad Antonovich, 46, Australia, 2021</strong></h2>', $body);
        self::assertStringContainsString('<h3><strong>The Danger Is Part of the Intended Effect</strong></h3>', $body);
        self::assertStringContainsString('<hr />', $body);
        self::assertStringNotContainsString('header-anchor-post', $body);
    }

    public function testFlagsAPaywallBannerAboveAnUndeclaredArticle(): void
    {
        // Nothing is declared, so the block's presence decides and a paywall-class banner above a free article
        // flags: an accepted trade-off, simplicity over a position guard.
        $result = $this->extractFixture('article-free-paywall-banner.html');

        self::assertTrue($result->ok);
        self::assertTrue($result->paywalled);
    }

    public function testTheJsonLdDeclarationDecidesAloneOverAPaywallBlock(): void
    {
        $result = $this->extractFixture('article-free-jsonld-true.html');

        self::assertTrue($result->ok);
        self::assertFalse($result->paywalled);
    }

    public function testRecoversEveryEmbedThePageCarriesEachUnderItsOwnSection(): void
    {
        $result = $this->extractFixture('media/multi-embed-page.html');

        self::assertTrue($result->ok);
        $html = (string) $result->contentHtml;
        preg_match_all('#youtube-nocookie\.com/embed/(aaaaaaaaaa\d)#', $html, $players);
        self::assertSame(['aaaaaaaaaa1', 'aaaaaaaaaa2', 'aaaaaaaaaa3', 'aaaaaaaaaa4'], $players[1]);
        // Under its own section, not above the lead: the first player follows the first section's prose.
        self::assertGreaterThan((int) strpos($html, 'The first remix took'), (int) strpos($html, 'aaaaaaaaaa1'));
        self::assertLessThan((int) strpos($html, 'The second remix dragged'), (int) strpos($html, 'aaaaaaaaaa1'));
    }

    public function testEmbedsAVideoTheSourcePageInjectsWithScriptOnly(): void
    {
        $result = $this->extractFixture('media/lionsroar-vimeo-script.html');

        self::assertTrue($result->ok);
        $html = (string) $result->contentHtml;
        self::assertStringContainsString('https://player.vimeo.com/video/1226652197', $html);
        // The footer's channel link is not a video id, so nothing YouTube is embedded.
        self::assertStringNotContainsString('youtube', $html);
    }

    /** Lazy pictures on data-srcset, in a custom element, a media-classed wrapper and a captioned figure. */
    public function testKeepsEveryPhotoOfAnImmersiveGalleryBesideItsCaption(): void
    {
        $html = $this->fixture('reader/article-immersive-gallery.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/immersive/story/index.html');

        self::assertTrue($result->ok);
        $body = (string) $result->contentHtml;
        foreach (['eclipse/shadows-750x422.webp', 'comet/starlink-750x422.webp', 'rock/alloy-750x751.jpg'] as $photo) {
            self::assertStringContainsString('https://site.test/immersive/story/assets/' . $photo, $body);
        }
        self::assertStringNotContainsString('sh-background-transition', $body);
        self::assertLessThan((int) strpos($body, 'Eclipse shadows.'), (int) strpos($body, 'eclipse/shadows'));
        self::assertLessThan((int) strpos($body, 'The Starlink way.'), (int) strpos($body, 'comet/starlink'));
        self::assertGreaterThan((int) strpos($body, 'Hiroshimaite.'), (int) strpos($body, 'rock/alloy'));
        self::assertLessThan((int) strpos($body, 'The nuclear detonation'), (int) strpos($body, 'rock/alloy'));
    }

    public function testPlacesTheBrightcovePlayerWhereTheBodyShowedItsThumbnail(): void
    {
        $html = $this->fixture('reader/media/aljazeera-brightcove.html');
        $result = $this->extractor(
            [new MockResponse($html, ['http_code' => 200])],
            ['www.aljazeera.com' => ['93.184.216.34']],
        )->extract('https://www.aljazeera.com/video/newsfeed/2026/8/20/harry-kane');

        self::assertTrue($result->ok);
        $body = (string) $result->contentHtml;
        self::assertMatchesRegularExpression(
            '#<a href="https://players\.brightcove\.net/665003303001/6tKQRAx7lu_default/index\.html'
            . '\?videoId(?:=|&\#61;)6403736850112"#',
            $body,
            'the Brightcove player is a link to the canonical videoId URL',
        );
        self::assertSame(
            1,
            substr_count($body, 'image-1787184739.jpg'),
            'the thumbnail is the poster inside the link, not a second picture',
        );
        self::assertLessThan(
            (int) strpos($body, 'English footballer Harry Kane won'),
            (int) strpos($body, 'players.brightcove.net'),
        );
    }

    /** The node's file plays in place of its thumbnail; the Brightcove page is not a second player. */
    public function testOneVideoObjectWithFileAndPlayerPageYieldsOnePlayer(): void
    {
        $html = $this->fixture('reader/media/aljazeera-file-and-brightcove.html');
        $result = $this->extractor(
            [new MockResponse($html, ['http_code' => 200])],
            ['www.aljazeera.com' => ['93.184.216.34']],
        )->extract('https://www.aljazeera.com/video/newsfeed/2026/9/2/video-chinese-president-xi');

        self::assertTrue($result->ok);
        $body = (string) $result->contentHtml;
        self::assertSame(1, substr_count($body, '<video'));
        self::assertStringContainsString('cb625c3e-c720-462f-8cc6-af9cad40a6c5/main.mp4', $body);
        self::assertStringNotContainsString('players.brightcove.net', $body);
    }

    /** ZDF: the stream is a <video> at the master its playlist URL redirects to. */
    public function testEmitsAnHlsStreamAsAVideoAtItsLanding(): void
    {
        $html = $this->fixture('reader/media/zdf-hls-video.html');
        $master = 'https://zdfvod.akamaized.net/i/mp4/none/zdf/26/08/260831_istaf_moma/1/'
            . '260831_istaf_moma,_508k_p9,_808k_p11,_1628k_p13,_3328k_p15,_6628k_p61,v17.mp4.csmil/master.m3u8';
        $result = $this->extractor(
            [
                new MockResponse($html, ['http_code' => 200]),
                new MockResponse('', ['http_code' => 301, 'response_headers' => ['location' => $master]]),
                new MockResponse('#EXTM3U', ['http_code' => 200]),
            ],
            ['www.zdfheute.de' => ['93.184.216.34'], 'zdfvod.akamaized.net' => ['93.184.216.35']],
        )->extract('https://www.zdfheute.de/video/zdf-morgenmagazin/istaf-berlin-em-stars-100.html');

        self::assertTrue($result->ok);
        $body = (string) $result->contentHtml;
        self::assertStringContainsString('src="' . $master . '"', $body);
        self::assertStringNotContainsString('zdfheute.de/api/video', $body);
        self::assertMatchesRegularExpression(
            '#<video[^>]*poster="https://www\.zdfheute\.de/assets/istaf-berlin-em-stars-102~1920x1080[^"]*"#',
            $body,
        );
        self::assertStringNotContainsString('ngp.zdf.de', $body);
    }

    /** The body opens with the player where the page had no URL at all, and no stacked lead. */
    public function testAYouTubeIdInADataAttributeBecomesTheLeadPlayer(): void
    {
        $html = $this->fixture('reader/media/guardian-youtube-atom.html');
        $url = 'https://www.theguardian.com/science/video/2026/sep/01'
            . '/could-humans-ever-communicate-with-whales-video';
        $result = $this->extractor(
            [new MockResponse($html, ['http_code' => 200])],
            ['www.theguardian.com' => ['93.184.216.34']],
        )->extract($url);

        self::assertTrue($result->ok);
        $body = (string) $result->contentHtml;
        self::assertMatchesRegularExpression(
            '#^<a [^>]*href="https://www\.youtube-nocookie\.com/embed/pz8VRrI0p0U"#',
            $body,
        );
        self::assertStringContainsString('src="https://i.ytimg.com/vi/pz8VRrI0p0U/hqdefault.jpg"', $body);
        self::assertSame(1, substr_count($body, '<img'), 'the top-placed player is the lead visual; no hero above it');
        self::assertStringNotContainsString('U8duwJ2mKWs', $body);
        self::assertStringContainsString('earliest known recording of whale song', $body);
    }

    /** Both players reach the body; the video carries the still the page drew beside it. */
    public function testABroadcastPageWithoutOgImageKeepsItsVideoBesideTheAudio(): void
    {
        $html = $this->fixture('reader/media/ard-broadcast-no-og-image.html');
        $result = $this->extractor(
            [new MockResponse($html, ['http_code' => 200])],
            ['www.tagesschau.de' => ['93.184.216.34']],
        )->extract('https://www.tagesschau.de/tagesschau_in_einfacher_sprache/tse-1410.html');

        self::assertTrue($result->ok);
        $body = (string) $result->contentHtml;
        self::assertMatchesRegularExpression(
            '#<video[^>]*src="https://tagesschau-progressive\.ard-mcdn\.de/video/2026/0902/'
                . 'TV-20260902-1804-0100\.[a-z]+\.h264\.mp4"#',
            $body,
        );
        self::assertMatchesRegularExpression(
            '#<video[^>]*poster="https://images\.tagesschau\.de/[^"]*sendungsbild-1789662[^"]*"#',
            $body,
        );
        $audioTag = '<audio controls preload="none" '
            . 'src="https://tagesschau-podcast.ard-mcdn.de/audio/2026/0902/TV-20260902-1804-0100.mp3"';
        self::assertStringContainsString($audioTag, $body);
        self::assertStringNotContainsString('sendungsbild-other', $body);
    }

    /** Three of four videos exist only as ids in the payload; the page's own template recovers them. */
    public function testRecoversTheVideosThePageNamesOnlyByASiblingId(): void
    {
        $html = $this->fixture('reader/media/zdf-sibling-video-configs.html');
        $landing = static fn (string $name): string => 'https://zdfvod.akamaized.net/i/mp4/none/zdf/26/09/'
            . $name . '/1/' . $name . ',_508k_p9,_6628k_p61,v17.mp4.csmil/master.m3u8';
        $pair = static fn (string $name): array => [
            new MockResponse('', ['http_code' => 301, 'response_headers' => ['location' => $landing($name)]]),
            new MockResponse('#EXTM3U', ['http_code' => 200]),
        ];
        $result = $this->extractor(
            [
                new MockResponse($html, ['http_code' => 200]),
                ...$pair('260902_russland_taktik_viu'),
                ...$pair('260902_leipzig_verdaechtige_interview_hli'),
                ...$pair('260902_clip_12_mom'),
                ...$pair('260825_hju_sgs_lange'),
            ],
            ['www.zdfheute.de' => ['93.184.216.34'], 'zdfvod.akamaized.net' => ['93.184.216.35']],
        )->extract('https://www.zdfheute.de/politik/deutschland/leipzig-drohne-sabotage-100.html');

        self::assertTrue($result->ok);
        $body = (string) $result->contentHtml;
        self::assertSame(4, substr_count($body, '<video'), 'the declared stream and its three siblings');
        $names = [
            '260902_russland_taktik_viu',
            '260902_leipzig_verdaechtige_interview_hli',
            '260902_clip_12_mom',
            '260825_hju_sgs_lange',
        ];
        foreach ($names as $name) {
            self::assertStringContainsString('src="' . $landing($name) . '"', $body);
        }
        self::assertSame(0, substr_count($body, '<img'), 'each player replaced its figure image; no picture was added');
        self::assertStringNotContainsString('zdfheute-politik-100', $body);
        self::assertLessThan(
            (int) strpos($body, 'Zwei Verdächtige sollen'),
            (int) strpos($body, '260902_russland_taktik_viu'),
            'the first player sits where its figure stood, before the second paragraph',
        );
    }

    public function testRendersASubstackAudioPostAsItsProseAndPlayer(): void
    {
        // A post without pictures reports the subscribe card as og:image, keeps its player's clock readouts as
        // paragraphs, links to itself with action=share, and plays through a bare script-driven <audio>.
        $body = $this->extractFixture('substack-audio-post.html')->contentHtml ?? '';

        self::assertStringNotContainsString('<img', $body, 'the subscribe card is not a lead');
        self::assertStringNotContainsString('0:00', $body);
        self::assertStringNotContainsString('13:34', $body);
        self::assertStringNotContainsString('Share', $body);
        self::assertMatchesRegularExpression('#<audio [^>]*controls[^>]*>#', $body);
        self::assertStringContainsString(
            'src="https://site.test/api/v1/audio/upload/7adcfe96-6a96-49c6-a26e-0192656e3c1a/src"',
            $body,
        );
        self::assertStringContainsString('rubber band collection', $body);
        self::assertStringContainsString('Thank you for subscribing', $body);
    }

    private function extractFixture(string $fixture): ExtractionResultModel
    {
        $html = $this->fixture('reader/' . $fixture);

        return $this->extractor([new MockResponse($html, ['http_code' => 200])])->extract('https://site.test/post');
    }

    public function testDecodesAPageWhoseCharsetOnlyTheHttpHeaderDeclares(): void
    {
        // A legacy site that states its charset in Content-Type alone.
        $html = $this->fixture('reader/article-windows-1252.html');
        $extractor = $this->extractor([new MockResponse($html, [
            'http_code' => 200,
            'response_headers' => ['content-type' => ['text/html; charset=windows-1252']],
        ])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        self::assertStringContainsString(self::WINDOWS_1252_SENTENCE, (string) $result->contentHtml);
        self::assertStringContainsString('The Real Headline — Site', (string) $result->title);
    }

    public function testDecodesAPageWhoseMetaDeclaresItsCharset(): void
    {
        $html = $this->fixture('reader/article-windows-1252-meta.html');
        $extractor = $this->extractor([new MockResponse($html, ['http_code' => 200])]);

        $result = $extractor->extract('https://site.test/post');

        self::assertTrue($result->ok);
        self::assertStringContainsString(self::WINDOWS_1252_SENTENCE, (string) $result->contentHtml);
    }
}
