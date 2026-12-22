<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\SocialAccount;
use App\Service\Content\Comments\CommentBodyRenderer;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Crypto\InstanceSecretCipher;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Sanitize\TrailingBlankRemover;
use App\Service\Foundation\Text\MarkdownHtml;
use App\Service\Ingestion\Refresh\PassFetcher\ConcurrentPassFetcher;
use App\Service\Outbound\Fetch\AnswerSettler\PassThroughSettler;
use App\Service\Outbound\Fetch\ConcurrentRequestEngine;
use App\Service\Outbound\Fetch\FeedFetcher\FeedFetcherInterface;
use App\Service\Outbound\Fetch\HostThrottle;
use App\Service\Outbound\Fetch\IpValidator;
use App\Service\Outbound\Fetch\UrlGuard;
use App\Service\Social\Bluesky\BlueskyApiClient;
use App\Service\Social\Bluesky\BlueskyIdentityResolver;
use App\Service\Social\Bluesky\BlueskyPostKeys;
use App\Service\Social\Bluesky\BlueskyPostLookup;
use App\Service\Social\Bluesky\BlueskyPublishedReplies;
use App\Service\Social\Bluesky\BlueskyRecords;
use App\Service\Social\Bluesky\BlueskySessionCache;
use App\Service\Social\Bluesky\BlueskySessionCipher;
use App\Service\Social\Bluesky\BlueskySessionOpener;
use App\Service\Social\Bluesky\BlueskySessions;
use App\Service\Social\Bluesky\BlueskyThreadReplies;
use App\Service\Social\Bluesky\BlueskyTimelineSource;
use App\Service\Social\Bluesky\BlueskyVideoUploads;
use App\Service\Social\BlueskyPost\AppViewClient;
use App\Service\Social\BlueskyPost\PostEmbedRenderer;
use App\Service\Social\Lemmy\LemmyAccountApi;
use App\Service\Social\Lemmy\LemmyApiClient;
use App\Service\Social\Lemmy\LemmyPostEntries;
use App\Service\Social\Lemmy\LemmyPrivateFeedRule;
use App\Service\Social\Lemmy\LemmySearchSource;
use App\Service\Social\Lemmy\LemmyTimelineSource;
use App\Service\Social\Mastodon\MastodonAccountApi;
use App\Service\Social\Mastodon\MastodonApiClient;
use App\Service\Social\Mastodon\MastodonInstanceConfiguration\MastodonInstanceConfiguration;
use App\Service\Social\Mastodon\MastodonPrivateFeedRule;
use App\Service\Social\Mastodon\MastodonReplyParents;
use App\Service\Social\Mastodon\MastodonSearchSource;
use App\Service\Social\Mastodon\MastodonStatusLookup;
use App\Service\Social\Mastodon\MastodonTimelineSource;
use App\Service\Social\Mastodon\MastodonUploadedMedia;
use App\Service\Social\Mastodon\MastodonVideoUploads;
use App\Service\Social\Media\MediaProcessingWait;
use App\Service\Social\Media\MediaUploadMemory;
use App\Service\Social\Social\SearchAnswers;
use App\Service\Social\Social\StoredCredential;
use App\Service\Social\Social\TimelineRounds;
use App\Service\Social\Social\TimelineSources;
use League\CommonMark\CommonMarkConverter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class SocialApiWiring
{
    use AssignsEntityIds;

    public const string RSS_HOST = 'news.example';

    private const string BLUESKY_HOST = 'pds.example.test';
    private const string VIDEO_HOST = 'video.bsky.app';
    private const string APP_VIEW_HOST = 'public.api.bsky.app';
    private const string MASTODON_HOST = 'mastodon.example';
    private const string OTHER_MASTODON_HOST = 'other.example';
    private const string ORIGIN_MASTODON_HOST = 'mastodon.social';
    private const string LEMMY_HOST = 'lemmy.example';
    private const string PUBLIC_ADDRESS = '93.184.216.34';
    private const int ACCOUNT_ID = 3;

    private function __construct()
    {
    }

    public static function blueskySessions(HttpClientInterface $http, ?ArrayAdapter $cache = null): BlueskySessions
    {
        $api = self::blueskyApi($http);

        return new BlueskySessions(
            $api,
            new BlueskySessionOpener($api, new StoredCredential(SocialAccounts::cipher())),
            self::blueskySessionCache($cache ?? new ArrayAdapter()),
        );
    }

    public static function blueskyApi(HttpClientInterface $http): BlueskyApiClient
    {
        return new BlueskyApiClient(
            FetchWiring::patientApiClient($http, self::guardFor(self::BLUESKY_HOST, self::VIDEO_HOST)),
        );
    }

    public static function blueskyVideoUploads(
        HttpClientInterface $http,
        ClockInterface $clock,
        ?ArrayAdapter $uploads = null,
    ): BlueskyVideoUploads {
        return new BlueskyVideoUploads(
            self::blueskySessions($http),
            self::blueskyApi($http),
            new MediaUploadMemory($uploads ?? new ArrayAdapter()),
            $clock,
            new MediaProcessingWait($clock),
        );
    }

    public static function blueskySessionCache(ArrayAdapter $cache): BlueskySessionCache
    {
        return new BlueskySessionCache($cache, new BlueskySessionCipher(new InstanceSecretCipher(str_repeat('k', 32))));
    }

    /** @param string $now when the records are written; their createdAt is its UTC time */
    public static function blueskyRecords(
        HttpClientInterface $http,
        string $now = '2026-10-13T08:30:00.123+02:00',
    ): BlueskyRecords {
        return new BlueskyRecords(
            self::blueskySessions($http),
            new NaiveUtcClock(new MockClock(new \DateTimeImmutable($now))),
        );
    }

    public static function blueskyPostKeys(
        ArrayAdapter $cache,
        string $now = '2026-10-13T08:30:00.123+02:00',
    ): BlueskyPostKeys {
        return new BlueskyPostKeys($cache, new NaiveUtcClock(new MockClock(new \DateTimeImmutable($now))));
    }

    /** Asks the account's PDS through $http and the public AppView through $appView. */
    public static function blueskyPublishedReplies(
        HttpClientInterface $http,
        FeedFetcherInterface $appView,
        ?HostThrottle $appViewThrottle = null,
    ): BlueskyPublishedReplies {
        $clock = new MockClock('2026-11-30 10:00:00');

        return new BlueskyPublishedReplies(
            new BlueskyPostLookup(self::blueskySessions($http)),
            new AppViewClient($appView, $appViewThrottle ?? new HostThrottle(new ArrayAdapter(clock: $clock), $clock)),
            new BlueskyThreadReplies(new PostEmbedRenderer(), self::commentBodyRenderer()),
        );
    }

    public static function blueskyIdentityResolver(HttpClientInterface $http): BlueskyIdentityResolver
    {
        return new BlueskyIdentityResolver(
            new BlueskyApiClient(FetchWiring::patientApiClient($http, self::guardFor(self::APP_VIEW_HOST))),
        );
    }

    public static function mastodonApiClient(HttpClientInterface $http): MastodonApiClient
    {
        $guard = self::guardFor(self::MASTODON_HOST, self::ORIGIN_MASTODON_HOST);

        return new MastodonApiClient(FetchWiring::patientApiClient($http, $guard));
    }

    public static function mastodonAccountApi(HttpClientInterface $http): MastodonAccountApi
    {
        return new MastodonAccountApi(self::mastodonApiClient($http), new StoredCredential(SocialAccounts::cipher()));
    }

    public static function mastodonInstanceConfiguration(HttpClientInterface $http): MastodonInstanceConfiguration
    {
        return new MastodonInstanceConfiguration(self::mastodonAccountApi($http), self::mastodonApiClient($http));
    }

    public static function mastodonVideoUploads(
        HttpClientInterface $http,
        ClockInterface $clock,
        ArrayAdapter $uploads,
    ): MastodonVideoUploads {
        return new MastodonVideoUploads(
            self::mastodonUploadedMedia($http, $clock, new MediaUploadMemory($uploads)),
            new MimeTypes(),
        );
    }

    public static function mastodonUploadedMedia(
        HttpClientInterface $http,
        ClockInterface $clock,
        MediaUploadMemory $uploads,
    ): MastodonUploadedMedia {
        return new MastodonUploadedMedia(self::mastodonAccountApi($http), $uploads, new MediaProcessingWait($clock));
    }

    public static function lemmyAccountApi(HttpClientInterface $http): LemmyAccountApi
    {
        return new LemmyAccountApi(self::lemmyApiClient($http), new StoredCredential(SocialAccounts::cipher()));
    }

    public static function lemmyApiClient(HttpClientInterface $http, string ...$otherHosts): LemmyApiClient
    {
        $guard = self::guardFor(self::LEMMY_HOST, ...$otherHosts);

        return new LemmyApiClient(FetchWiring::patientApiClient($http, $guard));
    }

    public static function lemmyPostEntries(): LemmyPostEntries
    {
        return new LemmyPostEntries(self::markdownHtml());
    }

    public static function mastodonSearchSource(
        HttpClientInterface $http,
        SearchAnswers $searchAnswers,
    ): MastodonSearchSource {
        return new MastodonSearchSource(self::mastodonAccountApi($http), new MastodonPrivateFeedRule(), $searchAnswers);
    }

    public static function lemmySearchSource(HttpClientInterface $http, SearchAnswers $searchAnswers): LemmySearchSource
    {
        return new LemmySearchSource(
            self::lemmyAccountApi($http),
            self::lemmyPostEntries(),
            new LemmyPrivateFeedRule(),
            $searchAnswers,
        );
    }

    /** The container's untrusted-Markdown converter, as config/services.yaml configures it. */
    public static function markdownHtml(): MarkdownHtml
    {
        return new MarkdownHtml(new CommonMarkConverter([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
            'max_delimiters_per_line' => 1000,
        ]));
    }

    public static function commentBodyRenderer(): CommentBodyRenderer
    {
        return new CommentBodyRenderer(self::markdownHtml(), new EntrySanitizer(new TrailingBlankRemover()));
    }

    public static function blueskyAccount(): SocialAccount
    {
        $account = SocialAccounts::bluesky();
        self::assignId($account, self::ACCOUNT_ID);

        return $account;
    }

    public static function mastodonAccount(): SocialAccount
    {
        $account = SocialAccounts::mastodon();
        self::assignId($account, self::ACCOUNT_ID);

        return $account;
    }

    public static function lemmyAccount(): SocialAccount
    {
        $account = SocialAccounts::lemmyOf(SocialAccounts::owner());
        self::assignId($account, self::ACCOUNT_ID);

        return $account;
    }

    public static function blueskySessionAnswer(string $accessJwt): MockResponse
    {
        return new MockResponse(json_encode(
            ['did' => 'did:plc:alice', 'handle' => 'alice.bsky.social', 'accessJwt' => $accessJwt],
            \JSON_THROW_ON_ERROR,
        ));
    }

    /** The refresh's pass fetcher over the real engine; every test host, RSS_HOST included, resolves to one address. */
    public static function passFetcher(
        HttpClientInterface $http,
        ArrayAdapter $cache,
        int $accountConcurrency = 3,
    ): ConcurrentPassFetcher {
        $guard = self::guardFor(
            self::BLUESKY_HOST,
            self::MASTODON_HOST,
            self::OTHER_MASTODON_HOST,
            self::LEMMY_HOST,
            self::RSS_HOST,
        );

        return new ConcurrentPassFetcher(
            FetchWiring::requestEngine($http, $guard, FetchWiring::egressProxy(null), 8),
            self::timelineRounds($http, $cache, $accountConcurrency),
            2,
        );
    }

    public static function requestEngine(HttpClientInterface $http): ConcurrentRequestEngine
    {
        $guard = self::guardFor(
            self::BLUESKY_HOST,
            self::MASTODON_HOST,
            self::OTHER_MASTODON_HOST,
            self::LEMMY_HOST,
            self::RSS_HOST,
        );

        return FetchWiring::requestEngine($http, $guard, FetchWiring::egressProxy(null), 8);
    }

    public static function timelineRounds(
        HttpClientInterface $http,
        ArrayAdapter $cache,
        int $accountConcurrency = 3,
    ): TimelineRounds {
        return new TimelineRounds(self::timelineSources($http, $cache), $accountConcurrency, 4);
    }

    public static function searchAnswers(HttpClientInterface $http, ArrayAdapter $cache): SearchAnswers
    {
        return new SearchAnswers(
            self::requestEngine($http),
            new PassThroughSettler(),
            self::timelineRounds($http, $cache),
        );
    }

    public static function mastodonTimelineSource(
        HttpClientInterface $http,
        ArrayAdapter $cache,
    ): MastodonTimelineSource {
        $mastodon = self::mastodonAccountApi($http);

        return new MastodonTimelineSource(
            $mastodon,
            self::mastodonSearchSource($http, self::searchAnswers($http, $cache)),
            new MastodonReplyParents(new MastodonStatusLookup($mastodon)),
        );
    }

    public static function timelineSources(HttpClientInterface $http, ArrayAdapter $cache): TimelineSources
    {
        return new TimelineSources(new ServiceLocator([
            TaggedItemOf::index(BlueskyTimelineSource::class)
                => static fn (): BlueskyTimelineSource => new BlueskyTimelineSource(
                    self::blueskySessions($http, $cache),
                ),
            TaggedItemOf::index(MastodonTimelineSource::class)
                => static fn (): MastodonTimelineSource => self::mastodonTimelineSource($http, $cache),
            TaggedItemOf::index(LemmyTimelineSource::class)
                => static fn (): LemmyTimelineSource => new LemmyTimelineSource(
                    self::lemmyAccountApi($http),
                    self::lemmyPostEntries(),
                    self::lemmySearchSource($http, self::searchAnswers($http, $cache)),
                ),
        ]));
    }

    private static function guardFor(string ...$hosts): UrlGuard
    {
        $addresses = array_fill_keys($hosts, [self::PUBLIC_ADDRESS]);

        return new UrlGuard(new StaticDnsResolver($addresses), new IpValidator());
    }
}
