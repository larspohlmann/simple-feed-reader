<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\Reader;

use App\Service\Content\Reader\Exception\PageFetchException;
use App\Service\Content\Reader\HtmlPageFetcher;
use App\Service\Content\Reader\MetaRefreshTarget;
use App\Service\Outbound\Fetch\DnsResolver\DnsResolverInterface;
use App\Service\Outbound\Fetch\IpValidator;
use App\Service\Outbound\Fetch\Model\ResponseSizeLimit;
use App\Service\Outbound\Fetch\UrlGuard;
use App\Tests\Support\CorruptGzip;
use App\Tests\Support\FetchWiring;
use App\Tests\Support\GzipBomb;
use App\Tests\Support\NoEgressProxy;
use App\Tests\Support\PinnedRequestOptions;
use App\Tests\Support\RecordingHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class HtmlPageFetcherTest extends TestCase
{
    use NoEgressProxy;

    /**
     * @param callable|iterable<MockResponse>|HttpClientInterface $responses
     * @param array<string, list<string>>     $dnsMap
     */
    private function fetcher(
        callable|iterable|HttpClientInterface $responses,
        array $dnsMap = ['example.com' => ['93.184.216.34']],
    ): HtmlPageFetcher {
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

        return new HtmlPageFetcher(
            FetchWiring::pageLanding(FetchWiring::redirectFollower(
                $responses instanceof HttpClientInterface ? $responses : new MockHttpClient($responses),
                $this->noEgressProxy(),
                new UrlGuard($resolver, new IpValidator()),
            )),
            new MetaRefreshTarget(),
        );
    }

    private static function metaRefresh(string $target): string
    {
        return '<html><head><meta http-equiv="refresh" content="0; url=' . $target . '">'
            . '</head><body>interstitial</body></html>';
    }

    public function testReturnsBodyAndFinalUrlOnSuccess(): void
    {
        $fetcher = $this->fetcher([new MockResponse('<html lang="en"><body>hi</body></html>', [
            'http_code' => 200,
        ])]);

        $result = $fetcher->fetch('https://example.com/post');

        self::assertStringContainsString('hi', $result->html);
        self::assertSame('https://example.com/post', $result->finalUrl);
    }

    public function testWrapsSsrfBlockInPageFetchException(): void
    {
        // Link-local IP literal (169.254.0.0/16) is rejected by the guard.
        $fetcher = $this->fetcher([]);

        $this->expectException(PageFetchException::class);
        $fetcher->fetch('http://169.254.169.254/latest/meta-data/');
    }

    public function testRejectsNon2xxWithTheStandardReasonPhrase(): void
    {
        $fetcher = $this->fetcher([new MockResponse('nope', ['http_code' => 404])]);

        $this->expectException(PageFetchException::class);
        $this->expectExceptionMessage('HTTP 404 Not Found');
        $fetcher->fetch('https://example.com/missing');
    }

    public function testNon2xxAppendsTheVisibleTextOfTheErrorBody(): void
    {
        $body = '<html><head><style>.x{color:red}</style></head><body>'
            . '<h1>Access Denied</h1><script>var blocked = 1;</script>'
            . '<p>Your request was blocked.</p></body></html>';
        $fetcher = $this->fetcher([new MockResponse($body, ['http_code' => 403])]);

        try {
            $fetcher->fetch('https://example.com/blocked');
            self::fail('expected a PageFetchException');
        } catch (PageFetchException $failure) {
            self::assertStringContainsString('HTTP 403 Forbidden', $failure->getMessage());
            self::assertStringContainsString('Access Denied', $failure->getMessage());
            self::assertStringContainsString('Your request was blocked.', $failure->getMessage());
            self::assertStringNotContainsString('color:red', $failure->getMessage());
            self::assertStringNotContainsString('var blocked', $failure->getMessage());
        }
    }

    public function testNon2xxWithAnEmptyBodyReportsOnlyTheStatus(): void
    {
        $fetcher = $this->fetcher([new MockResponse("   \n  ", ['http_code' => 404])]);

        try {
            $fetcher->fetch('https://example.com/missing');
            self::fail('expected a PageFetchException');
        } catch (PageFetchException $failure) {
            self::assertSame('HTTP 404 Not Found', $failure->getMessage());
        }
    }

    public function testNon2xxWithoutAStandardPhraseReportsTheBareCode(): void
    {
        $fetcher = $this->fetcher([new MockResponse("   \n  ", ['http_code' => 499])]);

        try {
            $fetcher->fetch('https://example.com/closed');
            self::fail('expected a PageFetchException');
        } catch (PageFetchException $failure) {
            self::assertSame('HTTP 499', $failure->getMessage());
        }
    }

    public function testSendsTheAcceptHeaderAndTimeBudgetForEveryFetch(): void
    {
        /** @var array<string, mixed> $seenOptions */
        $seenOptions = [];
        $fetcher = $this->fetcher(
            function (string $method, string $url, array $options) use (&$seenOptions): MockResponse {
                $seenOptions = $options;

                return new MockResponse('<html lang="en"><body>ok</body></html>', ['http_code' => 200]);
            },
        );

        $fetcher->fetch('https://example.com/post');

        /** @var list<string> $headers */
        $headers = $seenOptions['headers'];
        self::assertContains(
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            $headers,
        );
        self::assertSame(10.0, $seenOptions['timeout']);
        self::assertSame(20.0, $seenOptions['max_duration']);
        self::assertSame(0, $seenOptions['max_redirects']);
    }

    public function testAsksForACompressedPage(): void
    {
        /** @var list<string> $seenHeaders */
        $seenHeaders = [];
        $fetcher = $this->fetcher(
            function (string $method, string $url, array $options) use (&$seenHeaders): MockResponse {
                /** @var list<string> $headers */
                $headers = $options['headers'];
                $seenHeaders = $headers;

                return new MockResponse('<html lang="en"><body>ok</body></html>', ['http_code' => 200]);
            },
        );

        $fetcher->fetch('https://example.com/post');

        self::assertContains('Accept-Encoding: gzip, deflate', $seenHeaders);
        self::assertNotContains('Accept-Encoding: identity', $seenHeaders);
    }

    public function testAGzipPageLandsAsItsHtml(): void
    {
        $html = '<html lang="en"><body><p>compressed article</p></body></html>';
        $fetcher = $this->fetcher([new MockResponse((string) gzencode($html), [
            'http_code' => 200,
            'response_headers' => ['content-encoding' => 'gzip'],
        ])]);

        self::assertSame($html, $fetcher->fetch('https://example.com/post')->html);
    }

    public function testAGzipBombFailsAsAPageFetch(): void
    {
        $fetcher = $this->fetcher([new MockResponse(GzipBomb::inflatingTo(30_000_000), [
            'http_code' => 200,
            'response_headers' => ['content-encoding' => 'gzip'],
        ])]);

        $this->expectException(PageFetchException::class);
        $this->expectExceptionMessage('larger than the 3 MB limit');

        $fetcher->fetch('https://example.com/post');
    }

    public function testAPageOverTheLimitOnTheWireFailsAsAPageFetch(): void
    {
        $oversized = str_repeat('a', ResponseSizeLimit::Page->bytes() + 1);
        $fetcher = $this->fetcher([new MockResponse($oversized, ['http_code' => 200])]);

        $this->expectException(PageFetchException::class);
        $this->expectExceptionMessage('the response is larger than the 3 MB limit');

        $fetcher->fetch('https://example.com/post');
    }

    public function testAnUnsupportedEncodingFailsAsAPageFetch(): void
    {
        $fetcher = $this->fetcher([new MockResponse('brotli bytes', [
            'http_code' => 200,
            'response_headers' => ['content-encoding' => 'br'],
        ])]);

        $this->expectException(PageFetchException::class);
        $this->expectExceptionMessage('unsupported Content-Encoding "br"');

        $fetcher->fetch('https://example.com/post');
    }

    public function testAGzipErrorPageStillExplainsItself(): void
    {
        $errorPage = gzencode('<html><body><h1>Access Denied</h1></body></html>');
        $fetcher = $this->fetcher([new MockResponse((string) $errorPage, [
            'http_code' => 403,
            'response_headers' => ['content-encoding' => 'gzip'],
        ])]);

        $this->expectException(PageFetchException::class);
        $this->expectExceptionMessage('HTTP 403 Forbidden — Access Denied');

        $fetcher->fetch('https://example.com/blocked');
    }

    /** @return \Generator<int, string|\Throwable> */
    private static function bodyCutByTheNetwork(): \Generator
    {
        yield '<html><body>';
        yield new TransportException('connection reset');
    }

    public function testABodyCutByTheNetworkFailsAsAPageFetch(): void
    {
        $fetcher = $this->fetcher([new MockResponse(self::bodyCutByTheNetwork(), ['http_code' => 200])]);

        $this->expectException(PageFetchException::class);
        $this->expectExceptionMessage('connection reset');

        $fetcher->fetch('https://example.com/post');
    }

    /** @return iterable<string, array{MockResponse}> */
    public static function unreadableErrorPages(): iterable
    {
        yield 'corrupt gzip' => [new MockResponse(CorruptGzip::bytes(), [
            'http_code' => 404,
            'response_headers' => ['content-encoding' => 'gzip'],
        ])];
        yield 'cut by the network' => [new MockResponse(self::bodyCutByTheNetwork(), ['http_code' => 404])];
    }

    #[DataProvider('unreadableErrorPages')]
    public function testAnUnreadableErrorPageReportsOnlyTheStatus(MockResponse $errorPage): void
    {
        $fetcher = $this->fetcher([$errorPage]);

        try {
            $fetcher->fetch('https://example.com/missing');
            self::fail('expected a PageFetchException');
        } catch (PageFetchException $failure) {
            self::assertSame('HTTP 404 Not Found', $failure->getMessage());
        }
    }

    public function testFailsOverToIpv4WhenIpv6ConnectsButResetsBeforeHeaders(): void
    {
        // The both-families pin leads with IPv6. A route that connects and then resets at the TLS handshake
        // defeats happy-eyeballs, so the article must still load over IPv4.
        $fetcher = $this->fetcher(
            static function (string $method, string $url, array $options): MockResponse {
                /** @var array<string, string> $resolve */
                $resolve = $options['resolve'];
                $pinnedAddresses = $resolve['dual.example.com'];

                return str_contains($pinnedAddresses, ':')
                    ? new MockResponse('', ['error' => 'Connection reset by peer'])
                    : new MockResponse('<html lang="en"><body>article</body></html>', ['http_code' => 200]);
            },
            ['dual.example.com' => ['2606:2800:220:1:248:1893:25c8:1946', '93.184.216.34']],
        );

        $result = $fetcher->fetch('https://dual.example.com/post');

        self::assertStringContainsString('article', $result->html);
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

                return new MockResponse('<html lang="en"><body>ok</body></html>', ['http_code' => 200]);
            },
            ['dual.example.com' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']],
        );

        $fetcher->fetch('https://dual.example.com/post');

        self::assertSame('93.184.216.34,2606:2800:220:1:248:1893:25c8:1946', $seenResolve['dual.example.com']);
    }

    public function testTheClientRequestIsPersistentCappedAndStillPinned(): void
    {
        /** @var array<string, mixed> $seen */
        $seen = [];
        $fetcher = $this->fetcher(
            function (string $method, string $url, array $options) use (&$seen): MockResponse {
                $seen = $options;

                return new MockResponse('<html lang="en"><body>ok</body></html>', ['http_code' => 200]);
            },
        );

        $fetcher->fetch('https://example.com/post');

        PinnedRequestOptions::assertPersistentCappedAndPinned($seen);
    }

    public function testFollowsAZeroDelayMetaRefreshToTheArticle(): void
    {
        $fetcher = $this->fetcher([
            new MockResponse(self::metaRefresh('https://example.com/article'), ['http_code' => 200]),
            new MockResponse('<html><body>the real article</body></html>', ['http_code' => 200]),
        ]);

        $result = $fetcher->fetch('https://example.com/wall');

        self::assertStringContainsString('the real article', $result->html);
        self::assertSame('https://example.com/article', $result->finalUrl);
    }

    public function testLeavesANonZeroDelayMetaRefreshAlone(): void
    {
        $body = '<html><head><meta http-equiv="refresh" content="5; url=https://example.com/later">'
            . '</head><body>timed reload page</body></html>';
        $fetcher = $this->fetcher([new MockResponse($body, ['http_code' => 200])]);

        $result = $fetcher->fetch('https://example.com/wall');

        self::assertStringContainsString('timed reload page', $result->html);
        self::assertSame('https://example.com/wall', $result->finalUrl);
    }

    public function testStopsAMetaRefreshSelfLoopAtTheBudget(): void
    {
        $fetcher = $this->fetcher(
            static fn (): MockResponse => new MockResponse(
                self::metaRefresh('https://example.com/wall'),
                ['http_code' => 200],
            ),
        );

        $this->expectException(PageFetchException::class);
        $this->expectExceptionMessage('more than 5 redirects');
        $fetcher->fetch('https://example.com/wall');
    }

    public function testSharesOneBudgetAcrossHttpRedirectAndMetaHops(): void
    {
        $fetcher = $this->fetcher([
            new MockResponse('', ['http_code' => 301, 'response_headers' => ['location' => '/a']]),
            new MockResponse(self::metaRefresh('https://example.com/b'), ['http_code' => 200]),
            new MockResponse('', ['http_code' => 301, 'response_headers' => ['location' => '/c']]),
            new MockResponse(self::metaRefresh('https://example.com/d'), ['http_code' => 200]),
            new MockResponse('', ['http_code' => 301, 'response_headers' => ['location' => '/e']]),
            new MockResponse(self::metaRefresh('https://example.com/f'), ['http_code' => 200]),
        ]);

        $this->expectException(PageFetchException::class);
        $this->expectExceptionMessage('more than 5 redirects');
        $fetcher->fetch('https://example.com/start');
    }

    public function testARedirectToAPageCarryingTheRequestedUrlFailsAsAnInterstitial(): void
    {
        $client = RecordingHttpClient::over(new MockHttpClient([
            new MockResponse('', [
                'http_code' => Response::HTTP_FOUND,
                'response_headers' => [
                    'location' => 'https://example.com/consent?from=https%3A%2F%2Fexample.com%2Farticle',
                ],
            ]),
            new MockResponse(
                '<html lang="en"><body><h1>Accept cookies</h1></body></html>',
                ['http_code' => Response::HTTP_OK],
            ),
        ]));
        $fetcher = $this->fetcher($client);

        try {
            $fetcher->fetch('https://example.com/article');
            self::fail('Expected a PageFetchException');
        } catch (PageFetchException $exception) {
            self::assertStringContainsString('return-to interstitial', $exception->getMessage());
        }

        self::assertTrue($client->lastResponse()->getInfo('canceled'));
    }

    public function testRejectsA200ChallengeBody(): void
    {
        $body = '<html><body class="cf-browser-verification">Just a moment…</body></html>';
        $fetcher = $this->fetcher([new MockResponse($body, ['http_code' => 200])]);

        $this->expectException(PageFetchException::class);
        $fetcher->fetch('https://example.com/wall');
    }

    public function testSsrfGuardsAMetaRefreshTarget(): void
    {
        $fetcher = $this->fetcher(
            [new MockResponse(self::metaRefresh('http://internal.test/secret'), ['http_code' => 200])],
            ['example.com' => ['93.184.216.34'], 'internal.test' => ['10.0.0.1']],
        );

        $this->expectException(PageFetchException::class);
        $fetcher->fetch('https://example.com/wall');
    }

    public function testFollowsAMetaRefreshChainUpToTheFullBudget(): void
    {
        $fetcher = $this->fetcher([
            new MockResponse(self::metaRefresh('https://example.com/2'), ['http_code' => 200]),
            new MockResponse(self::metaRefresh('https://example.com/3'), ['http_code' => 200]),
            new MockResponse(self::metaRefresh('https://example.com/4'), ['http_code' => 200]),
            new MockResponse(self::metaRefresh('https://example.com/5'), ['http_code' => 200]),
            new MockResponse(self::metaRefresh('https://example.com/6'), ['http_code' => 200]),
            new MockResponse('<html><body>the real article</body></html>', ['http_code' => 200]),
        ]);

        $result = $fetcher->fetch('https://example.com/1');

        self::assertStringContainsString('the real article', $result->html);
        self::assertSame('https://example.com/6', $result->finalUrl);
    }

    public function testDecodesABodyWhoseCharsetOnlyTheHeaderDeclares(): void
    {
        // No <meta charset>, so the parser would otherwise read the Windows-1252 bytes as UTF-8 and render
        // mojibake.
        $fetcher = $this->fetcher([new MockResponse("<html lang=\"fr\"><body><p>Caf\xE9 cr\xE8me</p></body></html>", [
            'http_code' => 200,
            'response_headers' => ['content-type' => ['text/html; charset=windows-1252']],
        ])]);

        $result = $fetcher->fetch('https://example.com/post');

        self::assertStringContainsString('Café crème', $result->html);
    }

    public function testKeepsTheRawBodyWhenTheHeaderDeclaresUtf8(): void
    {
        $body = '<html lang="fr"><body><p>Café crème</p></body></html>';
        $fetcher = $this->fetcher([new MockResponse($body, [
            'http_code' => 200,
            'response_headers' => ['content-type' => ['text/html; charset=UTF-8']],
        ])]);

        self::assertSame($body, $fetcher->fetch('https://example.com/post')->html);
    }

    public function testKeepsTheRawBodyWhenTheHeaderCharsetIsUnknown(): void
    {
        $body = "<html lang=\"fr\"><body><p>Caf\xE9</p></body></html>";
        $fetcher = $this->fetcher([new MockResponse($body, [
            'http_code' => 200,
            'response_headers' => ['content-type' => ['text/html; charset=x-nonsense']],
        ])]);

        self::assertSame($body, $fetcher->fetch('https://example.com/post')->html);
    }
}
