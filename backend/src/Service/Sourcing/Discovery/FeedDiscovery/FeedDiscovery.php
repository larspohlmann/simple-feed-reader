<?php

declare(strict_types=1);

namespace App\Service\Sourcing\Discovery\FeedDiscovery;

use App\Enum\SourceFormat;
use App\Service\Ingestion\Parser\Exception\FeedParseException;
use App\Service\Ingestion\Parser\FeedParser;
use App\Service\Ingestion\Scraper\HtmlItemExtractor;
use App\Service\Outbound\Fetch\Exception\FeedThrottledException;
use App\Service\Outbound\Fetch\Exception\FeedUnreachableException;
use App\Service\Outbound\Fetch\Exception\FetchException;
use App\Service\Outbound\Fetch\Exception\ResponseTooLargeException;
use App\Service\Outbound\Fetch\FeedFetcher\FeedFetcherInterface;
use App\Service\Outbound\Fetch\Model\FetchResponseModel;
use App\Service\Outbound\Fetch\Pass\PageUrls;
use App\Service\Sourcing\Discovery\BotChallengePage;
use App\Service\Sourcing\Discovery\Exception\SiteThrottledException;
use App\Service\Sourcing\Discovery\FeedLinkScanner;
use App\Service\Sourcing\Discovery\FeedOffer\FeedOfferInterface;
use App\Service\Sourcing\Discovery\Model\DiscoveredFeedModel;
use App\Service\Sourcing\Discovery\Model\FeedCandidateModel;
use App\Service\Sourcing\Discovery\Model\FeedDiscoveryResultModel;
use App\Service\Sourcing\Discovery\Model\ScrapeFailureReason;
use App\Service\Sourcing\Discovery\Model\ScrapeFallback;
use App\Service\Sourcing\Discovery\ShareLinkFeed\ShareLinkFeedInterface;
use App\Service\Sourcing\Discovery\WellKnownFeedProbe;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns an entered URL into something to subscribe to, most certain source first: the URL as a feed, the feeds the
 * page links, then the feeds it implies, the feeds its site's home page links or implies, a feed under a conventional
 * path of the page, then of its site root, and last a 'scraped' candidate from the page.
 * A bad address is a scrapeFailureReason, not an exception; only a site that asked us to slow down throws.
 */
final readonly class FeedDiscovery implements FeedDiscoveryInterface
{
    /**
     * Statuses meaning "the site answered but refused us" — retrying won't help,
     * a feed URL might. 429 is NOT one of them: retrying is exactly what that
     * one asks for, and it arrives as its own FeedThrottledException.
     */
    private const array BLOCKED_STATUSES = [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN];

    /**
     * @param iterable<ShareLinkFeedInterface> $shareLinks
     * @param iterable<FeedOfferInterface>     $offers
     */
    public function __construct(
        private FeedFetcherInterface $fetcher,
        private FeedParser $parser,
        private HtmlItemExtractor $extractor,
        private FeedLinkScanner $links,
        private WellKnownFeedProbe $wellKnownFeeds,
        private BotChallengePage $botChallenge,
        #[AutowireIterator('app.share_link_feed')]
        private iterable $shareLinks,
        #[AutowireIterator('app.feed_offer')]
        private iterable $offers,
    ) {
    }

    public function discover(string $url, ScrapeFallback $fallback): FeedDiscoveryResultModel
    {
        $shareLinkFeed = $this->shareLinkFeed($url);
        if (null !== $shareLinkFeed) {
            return $shareLinkFeed;
        }

        try {
            $response = $this->fetcher->fetch($url);
        } catch (FeedThrottledException $exception) {
            // The site has just asked us to slow down; the parallel guesses are
            // the opposite of that, and each would draw its own 429.
            throw new SiteThrottledException($exception);
        } catch (FeedUnreachableException $exception) {
            return $this->feedTheSiteMightStillServe($url, $exception);
        } catch (ResponseTooLargeException) {
            return FeedDiscoveryResultModel::scrapeFailed(ScrapeFailureReason::TooLarge);
        } catch (FetchException) {
            // Gone, SSRF-blocked: nothing usable ever arrived.
            return FeedDiscoveryResultModel::scrapeFailed(ScrapeFailureReason::Unreachable);
        }

        $body = $response->modifiedBody();

        try {
            return $this->directFeed($response);
        } catch (FeedParseException) {
            // Not a feed — treat it as a page that may point at one.
        }

        // Unless a gate answered for the site. Its page points at no feed and
        // scrapes to nothing, so every step below would end in "no feed here" —
        // which is the one thing this answer does not mean.
        if ($this->botChallenge->wasReturned($body)) {
            return FeedDiscoveryResultModel::scrapeFailed(ScrapeFailureReason::Blocked);
        }

        // The page's own advertised feeds lead, and the dialog opens the first one expanded.
        $candidates = $this->collectAdvertisedFeeds($body, $response->finalUrl);

        return [] !== $candidates
            ? FeedDiscoveryResultModel::candidates($candidates)
            : $this->feedThePageNeverMentions($body, $response->finalUrl, $fallback);
    }

    /**
     * The feed a share link resolves to, or null when none resolves or the resolved address serves no feed: a
     * resolver guesses from the link's shape, so a wrong guess falls back to discovering the entered page.
     */
    private function shareLinkFeed(string $enteredUrl): ?FeedDiscoveryResultModel
    {
        $feedUrl = $this->shareLinkFeedUrl($enteredUrl);
        if (null === $feedUrl) {
            return null;
        }

        try {
            return $this->directFeed($this->fetcher->fetch($feedUrl));
        } catch (FetchException | FeedParseException) {
            return null;
        }
    }

    /** @throws FeedParseException when the body is not a feed */
    private function directFeed(FetchResponseModel $response): FeedDiscoveryResultModel
    {
        return FeedDiscoveryResultModel::directFeed(new DiscoveredFeedModel(
            $response->finalUrl,
            $this->parser->parse($response->modifiedBody()),
            $response->etag,
            $response->lastModified,
        ));
    }

    private function shareLinkFeedUrl(string $enteredUrl): ?string
    {
        foreach ($this->shareLinks as $shareLink) {
            $feedUrl = $shareLink->feedUrl($enteredUrl);
            if (null !== $feedUrl) {
                return $feedUrl;
            }
        }

        return null;
    }

    /** @return list<FeedCandidateModel> */
    private function collectAdvertisedFeeds(string $body, string $pageUrl): array
    {
        return $this->firstPerUrl([
            ...$this->links->scan($body, $pageUrl),
            ...$this->offered($body, $pageUrl),
        ]);
    }

    /**
     * @param list<FeedCandidateModel> $candidates
     * @return list<FeedCandidateModel>
     */
    private function firstPerUrl(array $candidates): array
    {
        $byUrl = [];
        foreach ($candidates as $candidate) {
            $byUrl[$candidate->url] ??= $candidate;
        }

        return array_values($byUrl);
    }

    /** @return list<FeedCandidateModel> */
    private function offered(string $body, string $pageUrl): array
    {
        $candidates = [];
        foreach ($this->offers as $offer) {
            $candidate = $offer->offer($body, $pageUrl);
            if (null !== $candidate) {
                $candidates[] = $candidate;
            }
        }

        return $candidates;
    }

    /**
     * The page arrived and points at no feed at all. Before synthesizing one from its article list, ask its site's home
     * page, then the conventional paths: a real feed the page merely forgot to advertise beats anything the scraper
     * can build.
     */
    private function feedThePageNeverMentions(
        string $body,
        string $finalUrl,
        ScrapeFallback $fallback,
    ): FeedDiscoveryResultModel {
        $pageUrls = new PageUrls($finalUrl);
        $homePageFeeds = $this->collectHomePageFeeds($pageUrls);
        if ([] !== $homePageFeeds) {
            $scraped = ScrapeFallback::Enabled === $fallback ? $this->parseScrapedCandidate($body, $finalUrl) : null;

            return FeedDiscoveryResultModel::candidates(
                null === $scraped ? $homePageFeeds : [...$homePageFeeds, $scraped],
            );
        }

        return $this->probedFeed($finalUrl)
            ?? $this->probedSiteRootFeed($pageUrls)
            ?? (ScrapeFallback::Enabled === $fallback
                ? $this->scrapeFallback($body, $finalUrl)
                : FeedDiscoveryResultModel::candidates([]));
    }

    /**
     * The feeds the home page of a deeper page's site links or implies, or none when the page is that home page or the
     * home page did not arrive.
     *
     * @return list<FeedCandidateModel>
     */
    private function collectHomePageFeeds(PageUrls $pageUrls): array
    {
        $origin = $pageUrls->origin();
        if (null === $origin || '/' === $pageUrls->path()) {
            return [];
        }

        try {
            $homePage = $this->fetcher->fetch($origin . '/');
        } catch (FeedThrottledException $exception) {
            throw new SiteThrottledException($exception);
        } catch (FetchException) {
            return [];
        }

        return $this->collectAdvertisedFeeds($homePage->modifiedBody(), $homePage->finalUrl);
    }

    /**
     * The page did not arrive, but its site may still serve a feed under a conventional path. Only worth probing when
     * the site answered for itself: no status (DNS, a dead connection) or a 5xx would fail the guesses the same way.
     */
    private function feedTheSiteMightStillServe(
        string $url,
        FeedUnreachableException $error,
    ): FeedDiscoveryResultModel {
        $status = $error->statusCode;
        if (null === $status || $status >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            return FeedDiscoveryResultModel::scrapeFailed(ScrapeFailureReason::Unreachable);
        }

        $reason = \in_array($status, self::BLOCKED_STATUSES, true)
            ? ScrapeFailureReason::Blocked
            : ScrapeFailureReason::Unreachable;

        return $this->probedFeed($url) ?? FeedDiscoveryResultModel::scrapeFailed($reason);
    }

    /**
     * A hit is reported as a direct feed rather than as a candidate: the probe
     * has already parsed the document, and a candidate would cost two more
     * requests (preview, then subscribe) to a host that just turned one down.
     */
    private function probedFeed(string $url): ?FeedDiscoveryResultModel
    {
        $probed = $this->wellKnownFeeds->probe($url);

        return null === $probed ? null : FeedDiscoveryResultModel::directFeed($probed);
    }

    /** The feed under the site root's conventional paths: a site may refuse its home page yet serve /feed. */
    private function probedSiteRootFeed(PageUrls $pageUrls): ?FeedDiscoveryResultModel
    {
        $origin = $pageUrls->origin();
        if (null === $origin || '/' === $pageUrls->path()) {
            return null;
        }

        return $this->probedFeed($origin . '/');
    }

    /**
     * Offers the page itself as a 'scraped' candidate, but only once the extractor gets an article list out of it, so
     * no candidate's first refresh is bound to fail. Keyed by the final URL, which the subscribe then stores.
     */
    private function scrapeFallback(string $body, string $finalUrl): FeedDiscoveryResultModel
    {
        $scraped = $this->parseScrapedCandidate($body, $finalUrl);

        return null === $scraped
            ? FeedDiscoveryResultModel::scrapeFailed(ScrapeFailureReason::NotScrapable)
            : FeedDiscoveryResultModel::candidates([$scraped]);
    }

    private function parseScrapedCandidate(string $body, string $finalUrl): ?FeedCandidateModel
    {
        try {
            $parsed = $this->extractor->extract($body, $finalUrl);
        } catch (\Throwable) {
            // Deliberately wider than HtmlExtractionException: an extractor
            // bug on exotic markup must degrade to "not scrapable", not 500
            // the subscribe endpoint.
            return null;
        }

        return new FeedCandidateModel($finalUrl, $parsed->title, SourceFormat::SCRAPED);
    }
}
