<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh\RefreshRunner;

use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\FeedStatus;
use App\Service\Ingestion\Refresh\Model\RefreshRequestModel;
use App\Service\Ingestion\Refresh\Model\RefreshTarget\EveryFeedTargetModel;
use App\Service\Ingestion\Refresh\PassFetcher\ConcurrentPassFetcher;
use App\Service\Ingestion\Refresh\RefreshRunner\RefreshRunner;
use App\Service\Outbound\Fetch\DnsResolver\DnsResolverInterface;
use App\Service\Outbound\Fetch\HostThrottle;
use App\Service\Outbound\Fetch\IpValidator;
use App\Service\Outbound\Fetch\Model\FetchResponseModel;
use App\Service\Outbound\Fetch\UrlGuard;
use App\Tests\DbTestCase;
use App\Tests\Support\FetchWiring;
use App\Tests\Support\HostThrottles;
use App\Tests\Support\NoEgressProxy;
use App\Tests\Support\RefreshRunners;
use App\Tests\Support\RoutedHttpClient;
use App\Tests\Support\SocialApiWiring;
use App\Tests\Support\StubFeedFetcher;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Drives the REAL ConcurrentPassFetcher through RefreshRunner: no other budget
 * test exercises BudgetedFeedQueue's lazy ticket generator against the real
 * concurrent engine once a budget forces a mid-batch stop.
 */
final class RefreshRunnerConcurrentFetchTest extends DbTestCase
{
    use NoEgressProxy;

    private MockClock $clock;
    private StubFeedFetcher $faviconFetcher;
    private User $subscriber;
    private HostThrottle $hostThrottle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-07-21 12:00:00', 'UTC');
        $this->hostThrottle = HostThrottles::build($this->clock);
        // Favicons keep the stub: the subject is the feed-fetch budget gate, and the real engine would need its own
        // SSRF-guarded MockHttpClient for the homepage fetches.
        $this->faviconFetcher = new StubFeedFetcher();
        // dueFeed() subscribes every fixture feed to this user so the orphan sweep never deletes it.
        $this->subscriber = new User('fixture-subscriber@example.com', $this->clock->now());
        $this->entityManager->persist($this->subscriber);
    }

    private function dueFeed(string $url): Feed
    {
        $feed = new Feed($url);
        $feed->scheduleNextFetchAt($this->clock->now()->modify('-1 hour'));
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($this->subscriber, $feed, $this->clock->now()));

        $origin = 'https://' . parse_url($url, \PHP_URL_HOST);
        $this->faviconFetcher->willReturn(
            $origin,
            FetchResponseModel::fetched($origin, false, '<html lang="en"></html>', null, null),
        );

        return $feed;
    }

    private function runner(ConcurrentPassFetcher $fetcher): RefreshRunner
    {
        return RefreshRunners::fromContainer(self::getContainer(), $this->entityManager, $this->clock)
            ->throttlingHostsWith($this->hostThrottle)
            ->build($fetcher, $this->faviconFetcher);
    }

    /**
     * Every URL resolves to the same public address; the SSRF rules themselves
     * are UrlGuard's own responsibility and already have their own tests.
     */
    private function concurrentFetcher(
        HttpClientInterface $httpClient,
        int $concurrency = 8,
        int $hostConcurrency = 100,
    ): ConcurrentPassFetcher {
        $resolver = new class () implements DnsResolverInterface {
            public function resolve(string $hostname): array
            {
                return ['93.184.216.34'];
            }
        };

        $urlGuard = new UrlGuard($resolver, new IpValidator());

        return new ConcurrentPassFetcher(
            FetchWiring::requestEngine($httpClient, $urlGuard, $this->noEgressProxy(), $concurrency, $this->clock),
            SocialApiWiring::timelineRounds($httpClient, new ArrayAdapter()),
            $this->hostThrottle,
            $hostConcurrency,
        );
    }

    private function rss(string $title, string $guid, string $link = 'https://example.com/p'): string
    {
        return /** @lang TEXT */ <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <rss version="2.0"><channel><title>{$title}</title>
            <item><title>Post</title><link>{$link}</link><guid>{$guid}</guid></item>
            </channel></rss>
            XML;
    }

    /**
     * A 304 answering a request that carried no validator confirms nothing, so the engine turns it into an empty
     * fetch, and the empty body fails the parse like any other unreadable document.
     */
    public function testANotModifiedToAnUnconditionalRequestIsRecordedAsAFailure(): void
    {
        $feed = $this->dueFeed('https://one.example.com/feed');
        $this->entityManager->flush();

        $fetcher = $this->concurrentFetcher(new MockHttpClient(new MockResponse('', ['http_code' => 304])));
        $report = $this->runner($fetcher)->run(RefreshRequestModel::allDue(300));

        self::assertSame(0, $report->notModified);
        self::assertSame(1, $report->failed);
        self::assertSame(FeedStatus::Erroring, $feed->getStatus());
    }

    public function testANotModifiedToAConditionalRequestKeepsTheFeedHealthy(): void
    {
        $feed = $this->dueFeed('https://one.example.com/feed');
        $feed->recordCacheValidators('"v1"', null);
        $this->entityManager->flush();

        $fetcher = $this->concurrentFetcher(new MockHttpClient(new MockResponse('', ['http_code' => 304])));
        $report = $this->runner($fetcher)->run(RefreshRequestModel::allDue(300));

        self::assertSame(1, $report->notModified);
        self::assertSame(0, $report->failed);
        self::assertSame(FeedStatus::Active, $feed->getStatus());
    }

    /**
     * BudgetedFeedQueue always starts the first feed and gates each later one on a 10-second margin, so a 5-second
     * budget lets one of three start. Under test: the real engine stops pulling tickets once the budget says no, and
     * the runner reports it; the gate's arithmetic is BudgetedFeedQueueTest's.
     */
    public function testTheBudgetGateStopsTheRealConcurrentEngineMidBatch(): void
    {
        $first = $this->dueFeed('https://one.example.com/feed');
        $second = $this->dueFeed('https://two.example.com/feed');
        $third = $this->dueFeed('https://three.example.com/feed');
        $this->entityManager->flush();

        $requests = 0;
        $httpClient = new MockHttpClient(
            function () use (&$requests): MockResponse {
                $requests++;

                return new MockResponse($this->rss('Concurrent', 'c-1'), ['http_code' => 200]);
            },
        );

        $fetcher = $this->concurrentFetcher($httpClient);

        $report = $this->runner($fetcher)->run(RefreshRequestModel::allDue(5));

        self::assertSame('partial', $report->status);
        self::assertSame(3, $report->total);
        self::assertSame(2, $report->skippedForBudget);
        // The seam under test: skipped tickets were never yielded, so
        // ConcurrentPassFetcher never pulled them off BudgetedFeedQueue's
        // generator and never asked the HTTP client for them.
        self::assertSame(1, $requests);
        self::assertSame(1, $report->fetched + $report->notModified + $report->failed);
        self::assertSame(
            $report->total,
            $report->skippedForBudget + $report->fetched + $report->notModified + $report->failed,
        );
        self::assertGreaterThan(0, $report->remaining);

        // The feed actually started is the earliest-due one (stable id order);
        // the two the budget deferred are still due for the next run and were
        // never touched.
        self::assertNotNull($first->getLastFetchedAt());
        self::assertNull($second->getLastFetchedAt());
        self::assertNull($third->getLastFetchedAt());
    }

    public function testAScheduledRunLeavesAWaitingHostAloneUntilTheWaitIsOver(): void
    {
        $waiting = $this->dueFeed('https://www.waiting.example.com/feed');
        $this->dueFeed('https://other.example.com/feed');
        $this->entityManager->flush();
        $this->hostThrottle->record('https://waiting.example.com/another-feed', 600);
        $http = RoutedHttpClient::answering(fn (): MockResponse => new MockResponse($this->rss('Other', 'o-1')));
        $runner = $this->runner($this->concurrentFetcher($http->client()));

        $report = $runner->run(RefreshRequestModel::allDue(300));

        self::assertSame(['GET https://other.example.com/feed'], $http->requestLines());
        self::assertSame(1, $report->throttled);
        self::assertSame(1, $report->fetched);
        self::assertSame(0, $report->failed);
        self::assertSame(0, $report->remaining);
        self::assertSame('completed', $report->status);
        self::assertSame(0, $runner->run(RefreshRequestModel::allDue(300))->total, 'no feed is due while it waits');
        $this->entityManager->refresh($waiting);
        self::assertSame('2026-07-21 13:00:00', $waiting->getNextFetchAt()?->format('Y-m-d H:i:s'));

        $this->clock->sleep(3600);
        $runner->run(RefreshRequestModel::allDue(300));
        self::assertContains('GET https://www.waiting.example.com/feed', $http->requestLines());
    }

    public function testAForcedRunAsksAWaitingHostAnyway(): void
    {
        $this->dueFeed('https://waiting.example.com/feed');
        $this->entityManager->flush();
        $this->hostThrottle->record('https://waiting.example.com/feed', 600);
        $http = RoutedHttpClient::answering(fn (): MockResponse => new MockResponse($this->rss('Waiting', 'w-1')));
        $request = RefreshRequestModel::forUser($this->subscriber->requireId(), new EveryFeedTargetModel(), 300);

        $report = $this->runner($this->concurrentFetcher($http->client()))->run($request);

        self::assertSame(['GET https://waiting.example.com/feed'], $http->requestLines());
        self::assertSame(1, $report->fetched);
        self::assertSame(0, $report->throttled);
    }

    public function testARateLimitedFeedHoldsBackItsHostsOtherFeedsInTheSameRun(): void
    {
        $this->dueFeed('https://rationing.example.com/one');
        $second = $this->dueFeed('https://rationing.example.com/two');
        $this->entityManager->flush();
        $http = RoutedHttpClient::answering(static fn (): MockResponse => new MockResponse('', [
            'http_code' => Response::HTTP_TOO_MANY_REQUESTS,
            'response_headers' => ['Retry-After' => '600'],
        ]));

        $report = $this->runner($this->concurrentFetcher($http->client(), hostConcurrency: 1))
            ->run(RefreshRequestModel::allDue(300));

        self::assertSame(['GET https://rationing.example.com/one'], $http->requestLines());
        self::assertSame(2, $report->throttled);
        self::assertSame(0, $report->remaining);
        self::assertSame('2026-07-21 13:00:00', $second->getNextFetchAt()?->format('Y-m-d H:i:s'));
    }

    public function testFeedsOfAWaitingHostDoNotCrowdOutOtherHosts(): void
    {
        $held = [];
        foreach (['one', 'two', 'three', 'four'] as $name) {
            $held[] = $this->dueFeed('https://rationing.example.com/' . $name);
        }
        $this->dueFeed('https://healthy.example.com/feed')
            ->scheduleNextFetchAt($this->clock->now()->modify('+2 minutes'));
        $this->entityManager->flush();
        $this->hostThrottle->record('https://rationing.example.com/one', 60);
        $http = RoutedHttpClient::answering(
            fn (string $method, string $url): MockResponse => str_contains($url, 'rationing')
                ? new MockResponse('', ['http_code' => Response::HTTP_TOO_MANY_REQUESTS])
                : new MockResponse($this->rss('Healthy', 'h-1')),
        );
        $runner = $this->runner($this->concurrentFetcher($http->client(), hostConcurrency: 1));
        $request = RefreshRequestModel::allDue(300)->limitedTo(2);

        $feedsPerPass = [];
        for ($pass = 0; $pass < 5; ++$pass) {
            $feedsPerPass[] = $runner->run($request)->total;
            $this->clock->sleep(60);
        }

        self::assertSame(
            ['GET https://rationing.example.com/three', 'GET https://healthy.example.com/feed'],
            $http->requestLines(),
        );
        self::assertSame([2, 2, 1, 0, 0], $feedsPerPass);
        self::assertSame(
            ['13:00:00', '13:00:00', '13:01:00', '13:01:00'],
            array_map(fn (Feed $feed): ?string => $this->readNextFetchTime($feed), $held),
        );
    }

    public function testEveryFeedOfAHostWithAQuotaGetsItsTurn(): void
    {
        $urls = array_map(
            static fn (int $number): string => 'https://rationing.example.com/' . $number,
            range(1, 6),
        );
        foreach ($urls as $url) {
            $this->dueFeed($url)->recordSuccessfulFetch($this->clock->now()->modify('-5 minutes'), 5);
        }
        $this->entityManager->flush();
        $answeredUrls = [];
        $http = RoutedHttpClient::answering(
            function (string $method, string $url) use (&$answeredUrls): MockResponse {
                $now = $this->clock->now()->getTimestamp();
                $window = intdiv($now, 600);
                if (\count($answeredUrls[$window] ?? []) === 2) {
                    return new MockResponse('', [
                        'http_code' => Response::HTTP_TOO_MANY_REQUESTS,
                        'response_headers' => ['Retry-After' => (string) (600 - $now % 600)],
                    ]);
                }
                $answeredUrls[$window][] = $url;

                return new MockResponse($this->rss('Busy', $url . '#' . $now, $url . '/' . $now));
            },
        );
        $runner = $this->runner($this->concurrentFetcher($http->client(), hostConcurrency: 1));

        for ($minute = 0; $minute < 30; ++$minute) {
            $runner->run(RefreshRequestModel::allDue(300));
            $this->clock->sleep(60);
        }

        self::assertSame(array_chunk($urls, 2), array_values($answeredUrls));
    }

    public function testAThrottledRedirectTargetDoesNotHoldBackTheFeedsOwnHost(): void
    {
        $redirected = $this->dueFeed('https://origin.example.com/one');
        $this->dueFeed('https://origin.example.com/two');
        $this->entityManager->flush();
        $http = new RoutedHttpClient([
            'GET https://origin.example.com/one' => new MockResponse('', [
                'http_code' => Response::HTTP_FOUND,
                'response_headers' => ['Location' => 'https://target.example.org/one'],
            ]),
            'GET https://target.example.org/one' => new MockResponse('', [
                'http_code' => Response::HTTP_SERVICE_UNAVAILABLE,
                'response_headers' => ['Retry-After' => '86400'],
            ]),
            'GET https://origin.example.com/two' => new MockResponse($this->rss('Two', 't-1')),
        ]);

        $report = $this->runner($this->concurrentFetcher($http->client(), concurrency: 1))
            ->run(RefreshRequestModel::allDue(300));

        self::assertSame(
            [
                'GET https://origin.example.com/one',
                'GET https://target.example.org/one',
                'GET https://origin.example.com/two',
            ],
            $http->requestLines(),
        );
        self::assertSame(1, $report->throttled);
        self::assertSame(1, $report->fetched);
        self::assertSame('2026-07-22 12:00:00', $redirected->getNextFetchAt()?->format('Y-m-d H:i:s'));
    }

    private function readNextFetchTime(Feed $feed): ?string
    {
        $this->entityManager->refresh($feed);

        return $feed->getNextFetchAt()?->format('H:i:s');
    }
}
