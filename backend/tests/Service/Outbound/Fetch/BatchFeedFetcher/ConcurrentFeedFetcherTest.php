<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Fetch\BatchFeedFetcher;

use App\Service\Outbound\Fetch\AnswerSettler\PassThroughSettler;
use App\Service\Outbound\Fetch\BatchFeedFetcher\ConcurrentFeedFetcher;
use App\Service\Outbound\Fetch\DnsResolver\DnsResolverInterface;
use App\Service\Outbound\Fetch\Exception\FeedGoneException;
use App\Service\Outbound\Fetch\Exception\FeedThrottledException;
use App\Service\Outbound\Fetch\Exception\FeedUnreachableException;
use App\Service\Outbound\Fetch\Exception\ResponseTooLargeException;
use App\Service\Outbound\Fetch\Exception\SsrfBlockedException;
use App\Service\Outbound\Fetch\IpValidator;
use App\Service\Outbound\Fetch\Model\FetchOutcomeModel;
use App\Service\Outbound\Fetch\Model\FetchTicketModel;
use App\Service\Outbound\Fetch\Model\ResponseSizeLimit;
use App\Service\Outbound\Fetch\UrlGuard;
use App\Tests\Support\FetchWiring;
use App\Tests\Support\NoEgressProxy;
use App\Tests\Support\PinnedRequestOptions;
use App\Tests\Support\ResponseCapturingHttpClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ConcurrentFeedFetcherTest extends TestCase
{
    use NoEgressProxy;

    /**
     * Every host in these tests resolves to one public address unless
     * $dnsOverrides says otherwise; the SSRF rules themselves are covered by
     * UrlGuard's own test.
     *
     * @param callable|iterable<MockResponse> $responses
     * @param array<string, list<string>>     $dnsOverrides
     */
    private function fetcher(
        callable|iterable $responses,
        int $concurrency = 4,
        array $dnsOverrides = [],
        int $hostConcurrency = 100,
    ): ConcurrentFeedFetcher {
        return $this->fetcherOver(new MockHttpClient($responses), $concurrency, $dnsOverrides, $hostConcurrency);
    }

    /** @param array<string, list<string>> $dnsOverrides */
    private function fetcherOver(
        HttpClientInterface $client,
        int $concurrency = 4,
        array $dnsOverrides = [],
        int $hostConcurrency = 100,
    ): ConcurrentFeedFetcher {
        $resolver = new class ($dnsOverrides) implements DnsResolverInterface {
            /** @param array<string, list<string>> $overrides */
            public function __construct(private readonly array $overrides)
            {
            }

            public function resolve(string $hostname): array
            {
                return $this->overrides[$hostname]
                    ?? ('blocked.example.com' === $hostname ? [] : ['93.184.216.34']);
            }
        };

        $urlGuard = new UrlGuard($resolver, new IpValidator());

        return new ConcurrentFeedFetcher(
            FetchWiring::requestEngine($client, $urlGuard, $this->noEgressProxy(), $concurrency),
            $hostConcurrency,
            new PassThroughSettler(),
        );
    }

    /**
     * @param iterable<int|string, FetchOutcomeModel> $outcomes
     *
     * @return array<int|string, FetchOutcomeModel>
     */
    private function collect(iterable $outcomes): array
    {
        $collected = [];
        foreach ($outcomes as $key => $outcome) {
            $collected[$key] = $outcome;
        }

        return $collected;
    }

    /**
     * A response factory that records the highest number of requests in flight at
     * once into $peakInFlight: it counts up when a request starts and down when
     * its body finishes. Callers assert the peak against the host cap.
     */
    private function peakTrackingResponder(int &$peakInFlight): callable
    {
        $inFlight = 0;

        return static function () use (&$inFlight, &$peakInFlight): MockResponse {
            ++$inFlight;
            $peakInFlight = max($peakInFlight, $inFlight);

            $body = (static function () use (&$inFlight): \Generator {
                yield '<rss/>';
                --$inFlight;
            })();

            return new MockResponse($body, ['http_code' => 200]);
        };
    }

    public function testRejectsAConcurrencyBelowOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Concurrency must be at least 1, got 0.');

        $this->fetcher([], concurrency: 0);
    }

    public function testRejectsAPerHostConcurrencyBelowOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Per-host concurrency must be at least 1, got 0.');

        $this->fetcher([], hostConcurrency: 0);
    }

    public function testFetchesASingleTicket(): void
    {
        $fetcher = $this->fetcher([new MockResponse('<rss/>', ['http_code' => 200])]);

        $outcomes = $this->collect($fetcher->fetchAll([7 => new FetchTicketModel('https://example.com/feed')]));

        self::assertCount(1, $outcomes);
        self::assertSame('<rss/>', $outcomes[7]->responseOrThrow()->modifiedBody());
    }

    public function testPinsEveryResolvedAddressSoTheClientCanFallBackAcrossFamilies(): void
    {
        /** @var array<string, string> $seenResolve */
        $seenResolve = [];
        $fetcher = $this->fetcher(
            function (string $method, string $url, array $options) use (&$seenResolve): MockResponse {
                /** @var array<string, string> $resolve */
                $resolve = $options['resolve'];
                $seenResolve = $resolve;

                return new MockResponse('<rss/>', ['http_code' => 200]);
            },
            dnsOverrides: ['www.fazemag.de' => ['178.77.107.162', '2a01:488:42:1000:b24d:6ba2:1e:a1ad']],
        );

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://www.fazemag.de/feed/')]));

        self::assertNull($outcomes[1]->failure());
        self::assertSame('178.77.107.162,2a01:488:42:1000:b24d:6ba2:1e:a1ad', $seenResolve['www.fazemag.de']);
    }

    public function testAFeedRequestIsPersistentCappedAndStillPinned(): void
    {
        /** @var array<string, mixed> $seen */
        $seen = [];
        $fetcher = $this->fetcher(
            function (string $method, string $url, array $options) use (&$seen): MockResponse {
                $seen = $options;

                return new MockResponse('<rss/>', ['http_code' => 200]);
            },
        );

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://example.com/feed')]));

        self::assertNull($outcomes[1]->failure());
        PinnedRequestOptions::assertPersistentCappedAndPinned($seen);
    }

    /**
     * The both-family pin leads with IPv6, which connects and then resets at TLS, so the feed must fall over to an
     * IPv4-only pin.
     */
    public function testFailsOverToIpv4WhenIpv6ConnectsButResetsBeforeHeaders(): void
    {
        /** @var list<string> $seenPins */
        $seenPins = [];
        $fetcher = $this->fetcher(
            function (string $method, string $url, array $options) use (&$seenPins): MockResponse {
                /** @var array<string, string> $resolve */
                $resolve = $options['resolve'];
                $pinnedAddresses = $resolve['www.heise.de'];
                $seenPins[] = $pinnedAddresses;

                return str_contains($pinnedAddresses, ':')
                    ? new MockResponse('', ['error' => 'Connection reset by peer'])
                    : new MockResponse('<rss/>', ['http_code' => 200]);
            },
            dnsOverrides: ['www.heise.de' => ['2a02:2e0:3fe:1001:7777:772e:2:85', '193.99.144.85']],
        );

        $ticket = new FetchTicketModel('https://www.heise.de/rss/heise-atom.xml');
        $outcomes = $this->collect($fetcher->fetchAll([1 => $ticket]));

        self::assertNull($outcomes[1]->failure());
        self::assertSame('<rss/>', $outcomes[1]->responseOrThrow()->modifiedBody());
        self::assertSame(
            ['2a02:2e0:3fe:1001:7777:772e:2:85,193.99.144.85', '193.99.144.85'],
            $seenPins,
        );
    }

    public function testFailsOverThroughEveryFamilyUntilOneAnswers(): void
    {
        // Both the combined pin and the IPv4-only pin reset; only the IPv6-only
        // pin answers. The fetcher must walk the whole attempt list, not stop
        // after the first fallback.
        $ipv6 = '2a02:2e0:3fe:1001:7777:772e:2:85';
        $ipv4 = '193.99.144.85';
        /** @var list<string> $seenPins */
        $seenPins = [];
        $fetcher = $this->fetcher(
            function (string $method, string $url, array $options) use (&$seenPins, $ipv6): MockResponse {
                /** @var array<string, string> $resolve */
                $resolve = $options['resolve'];
                $pinnedAddresses = $resolve['www.heise.de'];
                $seenPins[] = $pinnedAddresses;

                return $pinnedAddresses === $ipv6
                    ? new MockResponse('<rss/>', ['http_code' => 200])
                    : new MockResponse('', ['error' => 'Connection reset by peer']);
            },
            dnsOverrides: ['www.heise.de' => [$ipv6, $ipv4]],
        );

        $ticket = new FetchTicketModel('https://www.heise.de/rss/heise-atom.xml');
        $outcomes = $this->collect($fetcher->fetchAll([1 => $ticket]));

        self::assertSame('<rss/>', $outcomes[1]->responseOrThrow()->modifiedBody());
        self::assertSame([$ipv6 . ',' . $ipv4, $ipv4, $ipv6], $seenPins);
    }

    public function testFailsOverToIpv4WhenIpv6AnswersWithAnErrorStatus(): void
    {
        // IPv6 answers 403 while IPv4 serves 200: the error status must fall over to the family that answers.
        $ipv6 = '2a02:2e0:3fe:1001:7777:772e:2:85';
        $ipv4 = '193.99.144.85';
        $fetcher = $this->fetcher(
            function (string $method, string $url, array $options) use ($ipv4): MockResponse {
                /** @var array<string, string> $resolve */
                $resolve = $options['resolve'];

                return $resolve['taz.de'] === $ipv4
                    ? new MockResponse('<rss/>', ['http_code' => 200])
                    : new MockResponse('forbidden', ['http_code' => 403]);
            },
            dnsOverrides: ['taz.de' => [$ipv6, $ipv4]],
        );

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://taz.de/!p4608;rss/')]));

        self::assertSame('<rss/>', $outcomes[1]->responseOrThrow()->modifiedBody());
    }

    public function testAFailoverRetryCarriesItsOwnConnectToAlias(): void
    {
        /** @var list<string> $connectToPerAttempt */
        $connectToPerAttempt = [];
        $ipv4 = '193.99.144.85';
        $fetcher = $this->fetcher(
            function (string $method, string $url, array $options) use (&$connectToPerAttempt, $ipv4): MockResponse {
                /** @var array<string, string> $resolve */
                $resolve = $options['resolve'];
                $connectToPerAttempt[] = PinnedRequestOptions::connectTo($options);

                return $resolve['taz.de'] === $ipv4
                    ? new MockResponse('<rss/>', ['http_code' => 200])
                    : new MockResponse('forbidden', ['http_code' => 403]);
            },
            dnsOverrides: ['taz.de' => ['2a02:2e0:3fe:1001:7777:772e:2:85', $ipv4]],
        );

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://taz.de/!p4608;rss/')]));

        self::assertNull($outcomes[1]->failure());
        self::assertCount(2, $connectToPerAttempt);
        self::assertNotSame($connectToPerAttempt[0], $connectToPerAttempt[1]);
    }

    public function testAnOversizedBodyIsNotFailedOverToAnotherFamily(): void
    {
        // The cap would be exceeded on any family, so a second request is pure
        // waste: the oversized outcome stands after a single attempt.
        $requestCount = 0;
        $fetcher = $this->fetcher(
            function () use (&$requestCount): MockResponse {
                ++$requestCount;

                return new MockResponse(str_repeat('x', ResponseSizeLimit::Feed->bytes() + 1), ['http_code' => 200]);
            },
            dnsOverrides: ['dual.example.com' => ['2606:2800:220:1:248:1893:25c8:1946', '93.184.216.34']],
        );

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://dual.example.com/feed')]));

        self::assertInstanceOf(ResponseTooLargeException::class, $outcomes[1]->failure());
        self::assertSame(1, $requestCount);
    }

    public function testATimeoutIsNotFailedOverToAnotherFamily(): void
    {
        // A timeout is a slow family, not a dead route, so it stands even with a second family available.
        $requestCount = 0;
        $fetcher = $this->fetcher(
            function () use (&$requestCount): MockResponse {
                ++$requestCount;
                $body = (static function (): \Generator {
                    yield '<rss';
                    yield '';
                })();

                return new MockResponse($body, ['http_code' => 200]);
            },
            dnsOverrides: ['dual.example.com' => ['2606:2800:220:1:248:1893:25c8:1946', '93.184.216.34']],
        );

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://dual.example.com/feed')]));

        self::assertInstanceOf(FeedUnreachableException::class, $outcomes[1]->failure());
        self::assertSame(1, $requestCount);
    }

    public function testASingleFamilyTransportFailureIsNotRetried(): void
    {
        $requestCount = 0;
        $fetcher = $this->fetcher(
            function (string $method, string $url, array $options) use (&$requestCount): MockResponse {
                ++$requestCount;

                return new MockResponse('', ['error' => 'Connection reset by peer']);
            },
        );

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://example.com/feed')]));

        self::assertInstanceOf(FeedUnreachableException::class, $outcomes[1]->failure());
        // One family, so nothing to fall back to: exactly one request, no retry loop.
        self::assertSame(1, $requestCount);
    }

    public function testFetchesEveryTicketInABatch(): void
    {
        $fetcher = $this->fetcher(static fn (string $method, string $url): MockResponse => new MockResponse(
            '<rss><channel><title>' . $url . '</title></channel></rss>',
            ['http_code' => 200],
        ));

        $outcomes = $this->collect($fetcher->fetchAll([
            1 => new FetchTicketModel('https://one.example.com/feed'),
            2 => new FetchTicketModel('https://two.example.com/feed'),
            3 => new FetchTicketModel('https://three.example.com/feed'),
            4 => new FetchTicketModel('https://four.example.com/feed'),
            5 => new FetchTicketModel('https://five.example.com/feed'),
        ]));

        self::assertCount(5, $outcomes);
        foreach ([1, 2, 3, 4, 5] as $key) {
            self::assertNull($outcomes[$key]->failure(), sprintf('ticket %d should have succeeded', $key));
        }
        // Concurrency is 4, so the fifth only starts once a slot frees.
        self::assertStringContainsString('five.example.com', $outcomes[5]->responseOrThrow()->modifiedBody());
    }

    public function testOneFailureDoesNotAbandonTheRestOfTheBatch(): void
    {
        $fetcher = $this->fetcher(static fn (string $method, string $url): MockResponse => str_contains($url, 'bad')
            ? new MockResponse('', ['http_code' => 500])
            : new MockResponse('<rss/>', ['http_code' => 200]));

        $outcomes = $this->collect($fetcher->fetchAll([
            1 => new FetchTicketModel('https://good.example.com/feed'),
            2 => new FetchTicketModel('https://bad.example.com/feed'),
            3 => new FetchTicketModel('https://alsogood.example.com/feed'),
        ]));

        self::assertCount(3, $outcomes);
        self::assertNull($outcomes[1]->failure());
        self::assertInstanceOf(FeedUnreachableException::class, $outcomes[2]->failure());
        self::assertNull($outcomes[3]->failure());
    }

    public function testAGoneFeedIsReportedAsAnOutcomeNotAThrow(): void
    {
        $fetcher = $this->fetcher([new MockResponse('', ['http_code' => 410])]);

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://example.com/feed')]));

        self::assertInstanceOf(FeedGoneException::class, $outcomes[1]->failure());
    }

    public function testAnSsrfBlockIsReportedAsAnOutcomeNotAThrow(): void
    {
        $fetcher = $this->fetcher([]);

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://blocked.example.com/feed')]));

        self::assertInstanceOf(SsrfBlockedException::class, $outcomes[1]->failure());
    }

    public function testFollowsARedirectChainAndReportsItPermanent(): void
    {
        $fetcher = $this->fetcher([
            new MockResponse('', ['http_code' => 301, 'response_headers' => ['location' => 'https://example.com/one']]),
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => 'https://example.com/two']]),
            new MockResponse('<rss/>', ['http_code' => 200]),
        ]);

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://example.com/feed')]));

        $response = $outcomes[1]->responseOrThrow();
        self::assertSame('https://example.com/two', $response->finalUrl);
        self::assertTrue($response->permanentRedirect);
        self::assertSame('<rss/>', $response->modifiedBody());
    }

    /**
     * SECURITY: the guard runs per hop, not once per ticket. A feed that passes
     * on its first URL must not be able to redirect the fetcher onto a host the
     * guard would have rejected.
     */
    public function testARedirectOntoABlockedHostIsGuardedAgain(): void
    {
        $fetcher = $this->fetcher([
            new MockResponse('', [
                'http_code' => 302,
                'response_headers' => ['location' => 'https://blocked.example.com/feed'],
            ]),
        ]);

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://example.com/feed')]));

        self::assertInstanceOf(SsrfBlockedException::class, $outcomes[1]->failure());
    }

    public function testARedirectLoopIsCutOffAfterFiveHops(): void
    {
        $fetcher = $this->fetcher(static fn (): MockResponse => new MockResponse('', [
            'http_code' => 302,
            'response_headers' => ['location' => 'https://example.com/next'],
        ]));

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://example.com/feed')]));

        $failure = $outcomes[1]->failure();
        self::assertInstanceOf(FeedUnreachableException::class, $failure);
        self::assertStringContainsString('more than 5 redirects', $failure->getMessage());
    }

    public function testAFeedStillRedirectingDoesNotBlockOthersFromCompleting(): void
    {
        $redirects = 0;
        $requested = [];
        $fetcher = $this->fetcher(
            static function (string $method, string $url) use (&$redirects, &$requested): MockResponse {
                $requested[] = $url;

                if (str_contains($url, 'slow')) {
                    $redirects++;

                    return new MockResponse('', [
                        'http_code' => 302,
                        'response_headers' => ['location' => 'https://slow.example.com/hop' . $redirects],
                    ]);
                }

                return new MockResponse('<rss/>', ['http_code' => 200]);
            },
            concurrency: 2,
        );

        $outcomes = $this->collect($fetcher->fetchAll([
            1 => new FetchTicketModel('https://slow.example.com/feed'),
            2 => new FetchTicketModel('https://fast.example.com/feed'),
        ]));

        self::assertNull($outcomes[2]->failure());
        self::assertInstanceOf(FeedUnreachableException::class, $outcomes[1]->failure());

        // The fast feed goes on the wire second while the slow one is one hop in; run serially, it would be requested
        // seventh. That ordering, not both terminating, proves the overlap.
        self::assertSame(
            ['https://slow.example.com/feed', 'https://fast.example.com/feed'],
            \array_slice($requested, 0, 2),
        );
    }

    public function testAnIdleTimeoutMidResponseIsReportedAsAFailure(): void
    {
        // MockResponse turns an empty yield into an idle-timeout chunk.
        $body = (static function (): \Generator {
            yield '<rss';
            yield '';
        })();

        $fetcher = $this->fetcher([new MockResponse($body, ['http_code' => 200])]);

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://example.com/feed')]));

        $failure = $outcomes[1]->failure();
        self::assertInstanceOf(FeedUnreachableException::class, $failure);
        self::assertStringContainsString('timed out', $failure->getMessage());
    }

    public function testATransportErrorMidBodyIsReportedAsAFailure(): void
    {
        $body = (static function (): \Generator {
            yield '<rss';
            yield new TransportException('connection reset by peer');
        })();

        $fetcher = $this->fetcher([new MockResponse($body, ['http_code' => 200])]);

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://example.com/feed')]));

        $failure = $outcomes[1]->failure();
        self::assertInstanceOf(FeedUnreachableException::class, $failure);
        self::assertStringContainsString('connection reset by peer', $failure->getMessage());
    }

    /**
     * The size cap is enforced from inside on_progress, so the client wraps it;
     * the outcome must still carry the real cause rather than the wrapper.
     */
    public function testAnOversizedBodyIsReportedAsTooLarge(): void
    {
        $fetcher = $this->fetcher([
            new MockResponse(str_repeat('x', ResponseSizeLimit::Feed->bytes() + 1), ['http_code' => 200]),
        ]);

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://example.com/feed')]));

        self::assertInstanceOf(ResponseTooLargeException::class, $outcomes[1]->failure());
    }

    public function testTheWireGuardStopsTheDownloadOnceTheBodyPassesTheCap(): void
    {
        $chunksSent = 0;
        $body = (static function () use (&$chunksSent): \Generator {
            while ($chunksSent < 2 * intdiv(ResponseSizeLimit::Feed->bytes(), 1_000_000)) {
                ++$chunksSent;
                yield str_repeat('x', 1_000_000);
            }
        })();

        $outcomes = $this->collect($this->fetcher([new MockResponse($body, ['http_code' => 200])])
            ->fetchAll([1 => new FetchTicketModel('https://example.com/feed')]));

        self::assertInstanceOf(ResponseTooLargeException::class, $outcomes[1]->failure());
        self::assertLessThan(2 * intdiv(ResponseSizeLimit::Feed->bytes(), 1_000_000), $chunksSent);
    }

    public function testSendsConditionalGetHeaders(): void
    {
        $seenOptions = [];
        $fetcher = $this->fetcher(
            static function (string $method, string $url, array $options) use (&$seenOptions): MockResponse {
                $seenOptions = $options;

                return new MockResponse('', ['http_code' => 304]);
            },
        );

        $outcomes = $this->collect($fetcher->fetchAll([
            1 => new FetchTicketModel('https://example.com/feed', '"v1"', 'Mon, 20 Jul 2026 08:30:00 GMT'),
        ]));

        self::assertTrue($outcomes[1]->responseOrThrow()->notModified);

        // Only the field name is case-insensitive. The value is compared as sent,
        // so a mangled HTTP-date cannot pass for a well-formed one.
        $headers = [];
        foreach ((array) ($seenOptions['headers'] ?? []) as $header) {
            if (!\is_string($header)) {
                continue;
            }
            $parts = explode(': ', $header, 2);
            if (2 === \count($parts)) {
                $headers[strtolower($parts[0])] = $parts[1];
            }
        }
        self::assertSame('"v1"', $headers['if-none-match'] ?? null);
        self::assertSame('Mon, 20 Jul 2026 08:30:00 GMT', $headers['if-modified-since'] ?? null);
    }

    public function testAbandoningTheGeneratorCancelsWhatIsStillInFlight(): void
    {
        $started = 0;
        $fetcher = $this->fetcher(
            static function () use (&$started): MockResponse {
                $started++;

                return new MockResponse('<rss/>', ['http_code' => 200]);
            },
            concurrency: 3,
        );

        $tickets = [
            1 => new FetchTicketModel('https://one.example.com/feed'),
            2 => new FetchTicketModel('https://two.example.com/feed'),
            3 => new FetchTicketModel('https://three.example.com/feed'),
            4 => new FetchTicketModel('https://four.example.com/feed'),
            5 => new FetchTicketModel('https://five.example.com/feed'),
        ];

        foreach ($fetcher->fetchAll($tickets) as $outcome) {
            self::assertNull($outcome->failure());
            break;
        }

        // Three slots were filled; the fourth and fifth tickets were never
        // pulled, so an aborted run stops making requests instead of draining
        // the whole batch.
        self::assertSame(3, $started);
    }

    /**
     * The per-host cap holds a host to N requests in flight even when the global cap allows more, and a feed it defers
     * is paced, not failed.
     */
    public function testCapsConcurrentRequestsToOneHost(): void
    {
        $peakInFlight = 0;
        $fetcher = $this->fetcher(
            $this->peakTrackingResponder($peakInFlight),
            concurrency: 5,
            hostConcurrency: 2,
        );

        $tickets = [];
        foreach (range(1, 5) as $index) {
            $tickets[$index] = new FetchTicketModel(sprintf('https://one.example.com/feed%d', $index));
        }

        $outcomes = $this->collect($fetcher->fetchAll($tickets));

        self::assertCount(5, $outcomes);
        foreach ($outcomes as $key => $outcome) {
            self::assertNull($outcome->failure(), sprintf('feed %s should have succeeded', $key));
        }
        self::assertLessThanOrEqual(2, $peakInFlight, 'no more than two requests to the one host at once');
    }

    /**
     * A cap of one is the strictest legal setting: same-host requests are fully
     * serialised, never overlapping, and every feed still completes.
     */
    public function testAPerHostCapOfOneSerialisesTheHost(): void
    {
        $peakInFlight = 0;
        $fetcher = $this->fetcher(
            $this->peakTrackingResponder($peakInFlight),
            concurrency: 4,
            hostConcurrency: 1,
        );

        $outcomes = $this->collect($fetcher->fetchAll([
            1 => new FetchTicketModel('https://one.example.com/a'),
            2 => new FetchTicketModel('https://one.example.com/b'),
            3 => new FetchTicketModel('https://one.example.com/c'),
        ]));

        self::assertCount(3, $outcomes);
        foreach ($outcomes as $outcome) {
            self::assertNull($outcome->failure());
        }
        self::assertSame(1, $peakInFlight);
    }

    /**
     * The cap is per host, not global: while one host runs at capacity, a feed
     * on a different host is not held behind it — it opens its own requests up to
     * the same cap, and the global cap still bounds the total.
     */
    public function testAHostAtCapacityDoesNotBlockOtherHosts(): void
    {
        /** @var array<string, int> $inFlight */
        $inFlight = [];
        /** @var array<string, int> $peakInFlight */
        $peakInFlight = [];
        $fetcher = $this->fetcher(
            function (string $method, string $url) use (&$inFlight, &$peakInFlight): MockResponse {
                $host = (string) parse_url($url, \PHP_URL_HOST);
                $inFlight[$host] = ($inFlight[$host] ?? 0) + 1;
                $peakInFlight[$host] = max($peakInFlight[$host] ?? 0, $inFlight[$host]);

                $body = (function () use (&$inFlight, $host): \Generator {
                    yield '<rss/>';
                    --$inFlight[$host];
                })();

                return new MockResponse($body, ['http_code' => 200]);
            },
            concurrency: 6,
            hostConcurrency: 2,
        );

        $outcomes = $this->collect($fetcher->fetchAll([
            1 => new FetchTicketModel('https://busy.example.com/a'),
            2 => new FetchTicketModel('https://free.example.com/a'),
            3 => new FetchTicketModel('https://busy.example.com/b'),
            4 => new FetchTicketModel('https://free.example.com/b'),
            5 => new FetchTicketModel('https://busy.example.com/c'),
            6 => new FetchTicketModel('https://free.example.com/c'),
        ]));

        self::assertCount(6, $outcomes);
        foreach ($outcomes as $outcome) {
            self::assertNull($outcome->failure());
        }
        self::assertLessThanOrEqual(2, $peakInFlight['busy.example.com']);
        self::assertSame(
            2,
            $peakInFlight['free.example.com'],
            'the free host runs its own two in parallel rather than waiting behind the busy one',
        );
    }

    public function testSendsTheFeedAcceptTheAgentAndACompressedBodyRequest(): void
    {
        $seenHeaders = [];
        $fetcher = $this->fetcher(
            static function (string $method, string $url, array $options) use (&$seenHeaders): MockResponse {
                $seenHeaders = \is_array($options['normalized_headers'] ?? null) ? $options['normalized_headers'] : [];

                return new MockResponse('<rss/>', ['http_code' => 200]);
            },
        );

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://example.com/feed')]));

        self::assertNull($outcomes[1]->failure());

        self::assertSame(
            ['Accept: application/rss+xml, application/atom+xml, application/xml;q=0.9, text/xml;q=0.8, */*;q=0.1'],
            $seenHeaders['accept'] ?? null,
        );
        self::assertSame(['Accept-Encoding: gzip, deflate'], $seenHeaders['accept-encoding'] ?? null);
        self::assertSame(['User-Agent: TestAgent/1.0'], $seenHeaders['user-agent'] ?? null);
    }

    public function testBoundsEveryRequestByAnIdleTimeoutAndTwiceItOverall(): void
    {
        $seenOptions = [];
        $fetcher = $this->fetcher(
            static function (string $method, string $url, array $options) use (&$seenOptions): MockResponse {
                $seenOptions = $options;

                return new MockResponse('<rss/>', ['http_code' => 200]);
            },
        );

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://example.com/feed')]));

        self::assertNull($outcomes[1]->failure());

        self::assertSame(0, $seenOptions['max_redirects'] ?? null);
        self::assertSame(10.0, $seenOptions['timeout'] ?? null);
        self::assertSame(20.0, $seenOptions['max_duration'] ?? null);
    }

    public function testATicketThatCannotBeSentDoesNotHoldBackTheTicketsBehindIt(): void
    {
        $fetcher = $this->fetcher([new MockResponse('<rss/>', ['http_code' => 200])]);

        $outcomes = $this->collect($fetcher->fetchAll([
            1 => new FetchTicketModel('https://blocked.example.com/feed'),
            2 => new FetchTicketModel('https://example.com/feed'),
        ]));

        self::assertInstanceOf(SsrfBlockedException::class, $outcomes[1]->failure());
        self::assertNull($outcomes[2]->failure());
    }

    public function testAFailedOverTicketYieldsOnlyTheOutcomeOfItsLastAttempt(): void
    {
        $fetcher = $this->fetcher(
            static function (string $method, string $url, array $options): MockResponse {
                /** @var array<string, string> $resolve */
                $resolve = $options['resolve'];

                return str_contains($resolve['dual.example.com'], ':')
                    ? new MockResponse('', ['error' => 'Connection reset by peer'])
                    : new MockResponse('<rss/>', ['http_code' => 200]);
            },
            dnsOverrides: ['dual.example.com' => ['2a02:2e0:3fe:1001:7777:772e:2:85', '93.184.216.34']],
        );

        $yielded = [];
        foreach ($fetcher->fetchAll([1 => new FetchTicketModel('https://dual.example.com/feed')]) as $key => $outcome) {
            $yielded[] = [$key, $outcome->failure()];
        }

        self::assertSame([[1, null]], $yielded);
    }

    public function testASettledResponseIsCancelledSoItsConnectionIsFreed(): void
    {
        $client = new ResponseCapturingHttpClient([new MockResponse('<rss/>', ['http_code' => 200])]);

        $outcomes = $this->collect(
            $this->fetcherOver($client)->fetchAll([1 => new FetchTicketModel('https://example.com/feed')]),
        );

        self::assertNull($outcomes[1]->failure());

        self::assertNotNull($client->lastResponse);
        self::assertTrue($client->lastResponse->getInfo('canceled'));
    }

    public function testAbandoningTheGeneratorCancelsTheResponseStillInFlight(): void
    {
        $client = new ResponseCapturingHttpClient([
            new MockResponse('', ['http_code' => 304]),
            new MockResponse('<rss/>', ['http_code' => 200]),
        ]);

        $outcomes = $this->fetcherOver($client, concurrency: 2)->fetchAll([
            1 => new FetchTicketModel('https://one.example.com/feed'),
            2 => new FetchTicketModel('https://two.example.com/feed'),
        ]);
        foreach ($outcomes as $key => $outcome) {
            self::assertSame(1, $key);
            break;
        }
        unset($outcomes);

        self::assertNotNull($client->lastResponse);
        self::assertTrue($client->lastResponse->getInfo('canceled'));
    }

    public function testATooManyRequestsAnswerIsNotFailedOverToAnotherFamily(): void
    {
        $requests = 0;
        $fetcher = $this->fetcher(
            static function () use (&$requests): MockResponse {
                ++$requests;

                return new MockResponse('', ['http_code' => Response::HTTP_TOO_MANY_REQUESTS]);
            },
            dnsOverrides: ['dual.example.com' => ['2606:2800:220:1:248:1893:25c8:1946', '93.184.216.34']],
        );

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://dual.example.com/feed')]));

        self::assertInstanceOf(FeedThrottledException::class, $outcomes[1]->failure());
        self::assertSame(1, $requests);
    }

    public function testAnOutageThatNamesItsEndIsAskedOnce(): void
    {
        $requests = 0;
        $fetcher = $this->fetcher(
            static function () use (&$requests): MockResponse {
                ++$requests;

                return new MockResponse('', [
                    'http_code' => Response::HTTP_SERVICE_UNAVAILABLE,
                    'response_headers' => ['retry-after' => '120'],
                ]);
            },
            dnsOverrides: ['dual.example.com' => ['2606:2800:220:1:248:1893:25c8:1946', '93.184.216.34']],
        );

        $outcomes = $this->collect($fetcher->fetchAll([1 => new FetchTicketModel('https://dual.example.com/feed')]));

        self::assertInstanceOf(FeedThrottledException::class, $outcomes[1]->failure());
        self::assertSame(1, $requests);
    }
}
