<?php

declare(strict_types=1);

namespace App\Tests\Service\Sourcing\Discovery\FeedDiscovery;

use App\Service\Outbound\Fetch\Exception\FeedThrottledException;
use App\Service\Outbound\Fetch\Exception\FeedUnreachableException;
use App\Service\Outbound\Fetch\Exception\ResponseTooLargeException;
use App\Service\Outbound\Fetch\Exception\SsrfBlockedException;
use App\Service\Outbound\Fetch\Model\FetchResponseModel;
use App\Service\Sourcing\Discovery\Exception\SiteThrottledException;
use App\Service\Sourcing\Discovery\Model\ScrapeFailureReason;
use App\Service\Sourcing\Discovery\Model\ScrapeFallback;
use App\Tests\Service\Ingestion\Scraper\ScrapedFixtures;
use App\Tests\Service\Sourcing\Discovery\BuildsFeedDiscovery;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class FeedDiscoveryTest extends KernelTestCase
{
    use BuildsFeedDiscovery;
    use ScrapedFixtures;

    private const string ARTICLE_URL = 'https://blog.example/2026/12/post';

    private const string HOME_URL = 'https://blog.example/';

    private const string FEEDLESS_PAGE = '<!doctype html><html lang="en"><head><title>A post</title></head>'
        . '<body>Hi</body></html>';

    private const string HOME_PAGE_ADVERTISING_ATOM = '<!doctype html><html lang="en"><head><title>A blog</title>'
        . '<link rel="alternate" type="application/atom+xml" href="/atom.xml"></head><body>Hi</body></html>';

    private const string HOME_PAGE_ADVERTISING_ATOM_AND_RSS = '<!doctype html><html lang="en">'
        . '<head><title>A blog</title>'
        . '<link rel="alternate" type="application/atom+xml" href="/atom.xml">'
        . '<link rel="alternate" type="application/rss+xml" href="/rss.xml"></head><body>Hi</body></html>';

    public function testDirectFeedUrlReturnsCanonicalFinalUrl(): void
    {
        $xml = file_get_contents(__DIR__ . '/../../../../Fixtures/feeds/rss2-basic.xml');
        self::assertIsString($xml);

        $fetcher = $this->fetcherReturning('https://example.com/feed', 'https://example.com/feed.xml', $xml);

        $result = $this->discovery($fetcher)->discover('https://example.com/feed', ScrapeFallback::Enabled);

        self::assertNotNull($result->feed);
        self::assertSame('https://example.com/feed.xml', $result->feed->url);
        self::assertNull($result->scrapeFailureReason);
    }

    public function testHtmlPageReturnsResolvedCandidates(): void
    {
        $html = /** @lang TEXT */ <<<'HTML'
            <!doctype html><html><head>
              <link rel="alternate" type="application/rss+xml" title="Main" href="/rss.xml">
              <link rel="alternate" type="application/atom+xml" href="https://cdn.example.com/atom">
              <link rel="stylesheet" href="/style.css">
            </head><body>Hello</body></html>
            HTML;

        $fetcher = $this->fetcherReturning('https://example.com/blog', 'https://example.com/blog/', $html);

        $result = $this->discovery($fetcher)->discover('https://example.com/blog', ScrapeFallback::Enabled);

        self::assertNull($result->feed);
        self::assertNull($result->scrapeFailureReason);
        self::assertCount(2, $result->candidates);
        self::assertSame('https://example.com/rss.xml', $result->candidates[0]->url);
        self::assertSame('Main', $result->candidates[0]->title);
        self::assertSame('rss', $result->candidates[0]->format);
        self::assertSame('https://cdn.example.com/atom', $result->candidates[1]->url);
        self::assertNull($result->candidates[1]->title);
        self::assertSame('atom', $result->candidates[1]->format);
        // A page advertising native feeds gets NO synthetic scraped candidate
        // next to them — scraping is strictly the fallback.
        foreach ($result->candidates as $candidate) {
            self::assertNotSame('scraped', $candidate->format);
        }
    }

    public function testOffersTheNativeRssCandidateBeforeTheRestCandidate(): void
    {
        // @lang TEXT
        $html = /** @lang TEXT */ <<<'HTML'
            <!doctype html><html><head><title>WP Site</title>
              <link rel="alternate" type="application/rss+xml" href="/feed/">
              <link rel="https://api.w.org/" href="https://wp.example/wp-json/">
            </head><body>Hi</body></html>
            HTML;

        $postsUrl = 'https://wp.example/wp-json/wp/v2/posts?per_page=20'
            . '&_fields=id,date_gmt,link,guid,title,content,excerpt,jetpack_featured_media_url';

        $fetcher = $this->fetcherReturning('https://wp.example/', 'https://wp.example/', $html);
        $fetcher->willReturn(
            $postsUrl,
            FetchResponseModel::fetched(
                $postsUrl,
                permanentRedirect: false,
                body: '[{"id":1}]',
                etag: null,
                lastModified: null,
            ),
        );

        $result = $this->discovery($fetcher)->discover('https://wp.example/', ScrapeFallback::Enabled);

        self::assertCount(2, $result->candidates);
        self::assertSame('https://wp.example/feed/', $result->candidates[0]->url);
        self::assertSame('rss', $result->candidates[0]->format);
        self::assertSame('wp-json', $result->candidates[1]->format);
    }

    public function testEveryOfferThePageImpliesIsListed(): void
    {
        $html = /** @lang TEXT */ <<<'HTML'
            <!doctype html><html lang="en"><head><title>Both</title>
              <link rel="https://api.w.org/" href="https://wp.example/wp-json/">
              <meta property="al:ios:url" content="soundcloud://users:42">
            </head><body>Hi</body></html>
            HTML;

        $postsUrl = 'https://wp.example/wp-json/wp/v2/posts?per_page=20'
            . '&_fields=id,date_gmt,link,guid,title,content,excerpt,jetpack_featured_media_url';

        $fetcher = $this->fetcherReturning('https://wp.example/', 'https://wp.example/', $html);
        $fetcher->willReturn(
            $postsUrl,
            FetchResponseModel::fetched(
                $postsUrl,
                permanentRedirect: false,
                body: '[{"id":1}]',
                etag: null,
                lastModified: null,
            ),
        );

        $result = $this->discovery($fetcher)->discover('https://wp.example/', ScrapeFallback::Enabled);

        self::assertSame(
            [
                $postsUrl => 'wp-json',
                'https://feeds.soundcloud.com/users/soundcloud:users:42/sounds.rss' => 'rss',
            ],
            array_column($result->candidates, 'format', 'url'),
        );
    }

    public function testAnOfferedFeedThePageAlsoAdvertisesIsListedOnceWithThePagesLabel(): void
    {
        $html = /** @lang TEXT */ <<<'HTML'
            <!doctype html><html lang="en"><head><title>Mobitex</title>
              <link rel="alternate" type="application/rss+xml" title="Mobitex"
                    href="https://feeds.soundcloud.com/users/soundcloud:users:42/sounds.rss">
              <meta property="al:ios:url" content="soundcloud://users:42">
            </head><body>Hi</body></html>
            HTML;

        $fetcher = $this->fetcherReturning('https://sc.example/', 'https://sc.example/', $html);

        $result = $this->discovery($fetcher)->discover('https://sc.example/', ScrapeFallback::Enabled);

        self::assertCount(1, $result->candidates);
        self::assertSame('Mobitex', $result->candidates[0]->title);
        self::assertSame('rss', $result->candidates[0]->format);
    }

    public function testAGatedRestApiLeavesOnlyTheRssCandidate(): void
    {
        // @lang TEXT
        $html = /** @lang TEXT */ <<<'HTML'
            <!doctype html><html><head><title>WP Site</title>
              <link rel="alternate" type="application/rss+xml" href="/feed/">
              <link rel="https://api.w.org/" href="https://wp.example/wp-json/">
            </head><body>Hi</body></html>
            HTML;

        // Everything-else throws 404, so the posts probe fails and no candidate is offered.
        $fetcher = $this->fetcherReturning('https://wp.example/', 'https://wp.example/', $html);

        $result = $this->discovery($fetcher)->discover('https://wp.example/', ScrapeFallback::Enabled);

        self::assertCount(1, $result->candidates);
        self::assertSame('rss', $result->candidates[0]->format);
    }

    /**
     * The fixture page advertises no feed (its rel="alternate" links are hreflang alternates) but its article list
     * extracts, so the page itself becomes the one 'scraped' candidate, keyed by the fetch's final URL.
     */
    public function testFeedlessPageFallsBackToOneScrapedCandidate(): void
    {
        $fetcher = $this->fetcherReturning(
            'https://www.heise.de',
            'https://www.heise.de/',
            $this->scrapedFixture('heise-2026-07-23.html'),
        );

        $result = $this->discovery($fetcher)->discover('https://www.heise.de', ScrapeFallback::Enabled);

        self::assertNull($result->feed);
        self::assertNull($result->scrapeFailureReason);
        self::assertCount(1, $result->candidates);
        self::assertSame('https://www.heise.de/', $result->candidates[0]->url);
        self::assertSame('scraped', $result->candidates[0]->format);
        self::assertNotNull($result->candidates[0]->title);
    }

    /** A page that advertises nothing but links its feed in the footer still offers it. */
    public function testAPageWithoutAutodiscoveryOffersItsFeedShapedLink(): void
    {
        $html = /** @lang TEXT */ <<<'HTML'
            <!doctype html><html><head><title>A blog</title></head><body>
              <a href="/blog/feed" title="RSS">feed</a>
            </body></html>
            HTML;

        $fetcher = $this->fetcherReturning('https://example.com/blog/', 'https://example.com/blog/', $html);

        $result = $this->discovery($fetcher)->discover('https://example.com/blog/', ScrapeFallback::Enabled);

        self::assertCount(1, $result->candidates);
        self::assertSame('https://example.com/blog/feed', $result->candidates[0]->url);
        self::assertSame('feed', $result->candidates[0]->format);
    }

    /** A real feed under a conventional path beats a feed synthesized from the page. */
    public function testAScrapablePageStillPrefersAConventionalFeed(): void
    {
        $xml = file_get_contents(__DIR__ . '/../../../../Fixtures/feeds/rss2-basic.xml');
        self::assertIsString($xml);

        $fetcher = $this->fetcherReturning(
            'https://www.heise.de',
            'https://www.heise.de/',
            $this->scrapedFixture('heise-2026-07-23.html'),
        );
        $fetcher->willReturn('https://www.heise.de/.rss', FetchResponseModel::fetched(
            'https://www.heise.de/.rss',
            permanentRedirect: false,
            body: $xml,
            etag: null,
            lastModified: null,
        ));

        $result = $this->discovery($fetcher)->discover('https://www.heise.de', ScrapeFallback::Enabled);

        self::assertNotNull($result->feed);
        self::assertSame('https://www.heise.de/.rss', $result->feed->url);
    }

    public function testAccessDeniedStatusReportsBlockedWhenNoConventionalPathServesAFeed(): void
    {
        $fetcher = $this->fetcher();
        $fetcher->willThrow('https://forbidden.example.com', new FeedUnreachableException('x: HTTP 403', 403));

        $result = $this->discovery($fetcher)->discover('https://forbidden.example.com', ScrapeFallback::Enabled);

        self::assertNull($result->feed);
        self::assertSame(ScrapeFailureReason::Blocked, $result->scrapeFailureReason);
        self::assertSame([], $result->candidates);
    }

    /**
     * A bot gate answers with a success status, so only its body shows the refusal: Blocked, not "no feed here". The
     * scrape fallback is on because the challenge page must not become a scraped candidate either.
     */
    public function testACaptchaChallengeReportsBlockedRatherThanNoFeed(): void
    {
        $challenge = /** @lang TEXT */ '<html><head><link rel="icon" href="data:;">'
            . '<meta http-equiv="refresh" content="0;/.well-known/sgcaptcha/'
            . '?r=%2Ffeed%2F&y=ipc:81.169.144.135:1786832352.672"></meta></head></html>';

        $fetcher = $this->fetcherReturning(
            'https://decodedmagazine.com/feed/',
            'https://decodedmagazine.com/feed/',
            $challenge,
        );

        $result = $this->discovery($fetcher)->discover(
            'https://decodedmagazine.com/feed/',
            ScrapeFallback::Enabled,
        );

        self::assertNull($result->feed);
        self::assertSame(ScrapeFailureReason::Blocked, $result->scrapeFailureReason);
        self::assertSame([], $result->candidates);
    }

    /** The site refuses its own page but serves the feed under a conventional path, so the subscribe completes. */
    public function testARefusedPageSubscribesTheFeedFoundUnderAConventionalPath(): void
    {
        $xml = file_get_contents(__DIR__ . '/../../../../Fixtures/feeds/rss2-basic.xml');
        self::assertIsString($xml);

        $fetcher = $this->fetcher();
        $fetcher->willThrow('https://www.reddit.com/r/Bitwig/', new FeedUnreachableException('x: HTTP 403', 403));
        $fetcher->willReturn('https://www.reddit.com/r/Bitwig/.rss', FetchResponseModel::fetched(
            'https://www.reddit.com/r/Bitwig/.rss',
            permanentRedirect: false,
            body: $xml,
            etag: null,
            lastModified: null,
        ));

        $result = $this->discovery($fetcher)->discover('https://www.reddit.com/r/Bitwig/', ScrapeFallback::Enabled);

        self::assertNotNull($result->feed);
        self::assertSame('https://www.reddit.com/r/Bitwig/.rss', $result->feed->url);
        self::assertNull($result->scrapeFailureReason);
    }

    /** A 404 is an answer from a live site, so the conventional paths are worth asking for. */
    public function testAMissingPageSubscribesTheFeedFoundUnderAConventionalPath(): void
    {
        $xml = file_get_contents(__DIR__ . '/../../../../Fixtures/feeds/rss2-basic.xml');
        self::assertIsString($xml);

        $fetcher = $this->fetcher();
        $fetcher->willThrow('https://example.com/blog/', new FeedUnreachableException('x: HTTP 404', 404));
        $fetcher->willReturn('https://example.com/blog/feed', FetchResponseModel::fetched(
            'https://example.com/blog/feed',
            permanentRedirect: false,
            body: $xml,
            etag: null,
            lastModified: null,
        ));

        $result = $this->discovery($fetcher)->discover('https://example.com/blog/', ScrapeFallback::Enabled);

        self::assertNotNull($result->feed);
        self::assertSame('https://example.com/blog/feed', $result->feed->url);
    }

    public function testAMissingPageWithNoFeedAnywhereStillReportsUnreachable(): void
    {
        $fetcher = $this->fetcher();
        $fetcher->willThrow('https://example.com/typo', new FeedUnreachableException('x: HTTP 404', 404));

        $result = $this->discovery($fetcher)->discover('https://example.com/typo', ScrapeFallback::Enabled);

        self::assertSame(ScrapeFailureReason::Unreachable, $result->scrapeFailureReason);
        self::assertSame([], $result->candidates);
    }

    /**
     * The site has just asked us to slow down; six parallel guesses are the
     * opposite of that, and each would draw its own 429 anyway.
     */
    public function testARationingSiteIsNotAskedSixMoreQuestions(): void
    {
        $fetcher = $this->fetcher();
        $fetcher->willThrow('https://www.reddit.com/r/Bitwig/', new FeedThrottledException('x: HTTP 429', 60));

        try {
            $this->discovery($fetcher)->discover('https://www.reddit.com/r/Bitwig/', ScrapeFallback::Enabled);
            self::fail('A rationing site must throw, not report a result.');
        } catch (SiteThrottledException $exception) {
            self::assertInstanceOf(FeedThrottledException::class, $exception->getPrevious());
        }

        self::assertSame(['https://www.reddit.com/r/Bitwig/'], $fetcher->fetchedUrls);
    }

    /**
     * A server that is failing is failing for its feed too, and every guess
     * would land on the same fault — so an outage costs one request, not seven.
     */
    public function testAServerErrorReportsUnreachableWithoutProbing(): void
    {
        $fetcher = $this->fetcher();
        $fetcher->willThrow('https://outage.example.com', new FeedUnreachableException('x: HTTP 503', 503));

        $result = $this->discovery($fetcher)->discover('https://outage.example.com', ScrapeFallback::Enabled);

        self::assertSame(ScrapeFailureReason::Unreachable, $result->scrapeFailureReason);
        self::assertSame(['https://outage.example.com'], $fetcher->fetchedUrls);
    }

    /**
     * Nothing answered the first request, so nothing will answer six more —
     * each probe would cost a full timeout to confirm the host is still gone.
     */
    public function testTransportFailureReportsUnreachableWithoutProbing(): void
    {
        $fetcher = $this->fetcher();
        $fetcher->willThrow('https://nxdomain.example.com', new FeedUnreachableException('DNS', null));

        $result = $this->discovery($fetcher)->discover('https://nxdomain.example.com', ScrapeFallback::Enabled);

        self::assertSame(ScrapeFailureReason::Unreachable, $result->scrapeFailureReason);
        self::assertSame([], $result->candidates);
        self::assertSame(['https://nxdomain.example.com'], $fetcher->fetchedUrls);
    }

    public function testSsrfBlockedFetchReportsUnreachable(): void
    {
        $fetcher = $this->fetcher();
        $fetcher->willThrow('https://internal.example.com', new SsrfBlockedException('private address'));

        $result = $this->discovery($fetcher)->discover('https://internal.example.com', ScrapeFallback::Enabled);

        self::assertSame(ScrapeFailureReason::Unreachable, $result->scrapeFailureReason);
        self::assertSame([], $result->candidates);
    }

    public function testAnOversizedFeedReportsTooLargeWithoutProbing(): void
    {
        $fetcher = $this->fetcher();
        $fetcher->willThrow('https://podcast.example.com/feed', new ResponseTooLargeException('too large'));

        $result = $this->discovery($fetcher)->discover('https://podcast.example.com/feed', ScrapeFallback::Enabled);

        self::assertSame(ScrapeFailureReason::TooLarge, $result->scrapeFailureReason);
        self::assertSame([], $result->candidates);
        self::assertSame(['https://podcast.example.com/feed'], $fetcher->fetchedUrls);
    }

    public function testArticleFreePageReportsNotScrapable(): void
    {
        $fetcher = $this->fetcherReturning(
            'https://example.com/plain',
            'https://example.com/plain',
            $this->scrapedFixture('nav-only.html'),
        );

        $result = $this->discovery($fetcher)->discover('https://example.com/plain', ScrapeFallback::Enabled);

        self::assertNull($result->feed);
        self::assertSame(ScrapeFailureReason::NotScrapable, $result->scrapeFailureReason);
        self::assertSame([], $result->candidates);
    }

    public function testEmptyBodyReportsNotScrapable(): void
    {
        $fetcher = $this->fetcherReturning('https://example.com/empty', 'https://example.com/empty', '   ');

        $result = $this->discovery($fetcher)->discover('https://example.com/empty', ScrapeFallback::Enabled);

        self::assertSame(ScrapeFailureReason::NotScrapable, $result->scrapeFailureReason);
        self::assertSame([], $result->candidates);
    }

    public function testAScrapablePageOffersNoCandidateWhenTheFallbackIsDisabled(): void
    {
        $fetcher = $this->fetcherReturning(
            'https://example.com/blog',
            'https://example.com/blog',
            $this->scrapedFixture('heise-2026-07-23.html'),
        );

        $result = $this->discovery($fetcher)->discover('https://example.com/blog', ScrapeFallback::Disabled);

        self::assertNull($result->feed);
        self::assertSame([], $result->candidates);
        // A null reason is what makes the dialog render its plain "no feed
        // found" state instead of a scrape-flavoured warning.
        self::assertNull($result->scrapeFailureReason);
    }

    public function testAnEmptyBodyReportsNoReasonWhenTheFallbackIsDisabled(): void
    {
        $fetcher = $this->fetcherReturning('https://example.com/blank', 'https://example.com/blank', '   ');

        $result = $this->discovery($fetcher)->discover('https://example.com/blank', ScrapeFallback::Disabled);

        self::assertSame([], $result->candidates);
        self::assertNull($result->scrapeFailureReason);
    }

    public function testAnUnreachableSiteStillReportsItsReasonWhenTheFallbackIsDisabled(): void
    {
        $fetcher = $this->fetcher();
        $fetcher->willThrow('https://example.com/gone', new FeedUnreachableException('gone', 404));

        $result = $this->discovery($fetcher)->discover('https://example.com/gone', ScrapeFallback::Disabled);

        self::assertSame(ScrapeFailureReason::Unreachable, $result->scrapeFailureReason);
    }

    public function testAnArticleWithoutFeedLinksListsTheFeedItsHomePageAdvertises(): void
    {
        $fetcher = $this->fetcherReturning(self::ARTICLE_URL, self::ARTICLE_URL, self::FEEDLESS_PAGE);
        $fetcher->willReturnBody(self::HOME_URL, self::HOME_PAGE_ADVERTISING_ATOM);

        $result = $this->discovery($fetcher)->discover(self::ARTICLE_URL, ScrapeFallback::Disabled);

        self::assertSame(['https://blog.example/atom.xml'], array_column($result->candidates, 'url'));
    }

    public function testTheArticlesScrapedCandidateFollowsTheHomePagesFeeds(): void
    {
        $fetcher = $this->fetcherReturning(
            self::ARTICLE_URL,
            self::ARTICLE_URL,
            $this->scrapedFixture('heise-2026-07-23.html'),
        );
        $fetcher->willReturnBody(self::HOME_URL, self::HOME_PAGE_ADVERTISING_ATOM_AND_RSS);

        $result = $this->discovery($fetcher)->discover(self::ARTICLE_URL, ScrapeFallback::Enabled);

        self::assertSame(
            [
                'https://blog.example/atom.xml' => 'atom',
                'https://blog.example/rss.xml' => 'rss',
                self::ARTICLE_URL => 'scraped',
            ],
            array_column($result->candidates, 'format', 'url'),
        );
    }

    public function testHomePageFeedsStandAloneWhenTheArticleDoesNotScrape(): void
    {
        $fetcher = $this->fetcherReturning(self::ARTICLE_URL, self::ARTICLE_URL, self::FEEDLESS_PAGE);
        $fetcher->willReturnBody(self::HOME_URL, self::HOME_PAGE_ADVERTISING_ATOM);

        $result = $this->discovery($fetcher)->discover(self::ARTICLE_URL, ScrapeFallback::Enabled);

        self::assertSame(['https://blog.example/atom.xml'], array_column($result->candidates, 'url'));
        self::assertNull($result->scrapeFailureReason);
    }

    public function testAPageThatAdvertisesItsOwnFeedNeverFetchesTheHomePage(): void
    {
        $fetcher = $this->fetcherReturning(self::ARTICLE_URL, self::ARTICLE_URL, self::HOME_PAGE_ADVERTISING_ATOM);

        $this->discovery($fetcher)->discover(self::ARTICLE_URL, ScrapeFallback::Enabled);

        self::assertNotContains(self::HOME_URL, $fetcher->fetchedUrls);
    }

    public function testAHomePageIsNotFetchedTwice(): void
    {
        $fetcher = $this->fetcherReturning(self::HOME_URL, self::HOME_URL, self::FEEDLESS_PAGE);

        $this->discovery($fetcher)->discover(self::HOME_URL, ScrapeFallback::Enabled);

        self::assertCount(1, array_keys($fetcher->fetchedUrls, self::HOME_URL, true));
    }

    public function testAFailingHomePageLeavesTodaysResult(): void
    {
        $fetcher = $this->fetcherReturning(self::ARTICLE_URL, self::ARTICLE_URL, self::FEEDLESS_PAGE);
        $fetcher->willReturn(self::ARTICLE_URL . '/.rss', FetchResponseModel::fetched(
            self::ARTICLE_URL . '/.rss',
            permanentRedirect: false,
            body: $this->rss2BasicXml(),
            etag: null,
            lastModified: null,
        ));

        $result = $this->discovery($fetcher)->discover(self::ARTICLE_URL, ScrapeFallback::Enabled);

        self::assertContains(self::HOME_URL, $fetcher->fetchedUrls);
        self::assertNotNull($result->feed);
        self::assertSame(self::ARTICLE_URL . '/.rss', $result->feed->url);
    }

    public function testAnArticleWhoseHomePageRefusesUsSubscribesTheFeedUnderTheSiteRoot(): void
    {
        $fetcher = $this->fetcherReturning(self::ARTICLE_URL, self::ARTICLE_URL, self::FEEDLESS_PAGE);
        $fetcher->willThrow(self::HOME_URL, new FeedUnreachableException('x: HTTP 403', 403));
        $fetcher->willReturn(self::HOME_URL . 'feed', FetchResponseModel::fetched(
            self::HOME_URL . 'feed/',
            permanentRedirect: false,
            body: $this->rss2BasicXml(),
            etag: null,
            lastModified: null,
        ));

        $result = $this->discovery($fetcher)->discover(self::ARTICLE_URL, ScrapeFallback::Enabled);

        self::assertNotNull($result->feed);
        self::assertSame(self::HOME_URL . 'feed/', $result->feed->url);
    }

    public function testAFeedUnderTheArticlesOwnPathBeatsOneUnderTheSiteRoot(): void
    {
        $fetcher = $this->fetcherReturning(self::ARTICLE_URL, self::ARTICLE_URL, self::FEEDLESS_PAGE);
        foreach ([self::ARTICLE_URL . '/.rss', self::HOME_URL . '.rss'] as $feedUrl) {
            $fetcher->willReturn($feedUrl, FetchResponseModel::fetched(
                $feedUrl,
                permanentRedirect: false,
                body: $this->rss2BasicXml(),
                etag: null,
                lastModified: null,
            ));
        }

        $result = $this->discovery($fetcher)->discover(self::ARTICLE_URL, ScrapeFallback::Enabled);

        self::assertNotNull($result->feed);
        self::assertSame(self::ARTICLE_URL . '/.rss', $result->feed->url);
        self::assertNotContains(self::HOME_URL . '.rss', $fetcher->fetchedUrls);
    }

    public function testAHomePageIsProbedOnlyOnce(): void
    {
        $fetcher = $this->fetcherReturning(self::HOME_URL, self::HOME_URL, self::FEEDLESS_PAGE);

        $this->discovery($fetcher)->discover(self::HOME_URL, ScrapeFallback::Enabled);

        self::assertCount(1, array_keys($fetcher->fetchedUrls, self::HOME_URL . 'feed', true));
    }

    public function testARationingHomePageEndsDiscovery(): void
    {
        $fetcher = $this->fetcherReturning(self::ARTICLE_URL, self::ARTICLE_URL, self::FEEDLESS_PAGE);
        $fetcher->willThrow(self::HOME_URL, new FeedThrottledException('x: HTTP 429', 60));

        $this->expectException(SiteThrottledException::class);

        $this->discovery($fetcher)->discover(self::ARTICLE_URL, ScrapeFallback::Enabled);
    }
}
