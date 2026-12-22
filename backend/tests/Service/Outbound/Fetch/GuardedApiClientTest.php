<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Fetch;

use App\Enum\ProxyType;
use App\Service\Outbound\Fetch\Exception\DirectRouteUnavailableException;
use App\Service\Outbound\Fetch\Exception\FetchException;
use App\Service\Outbound\Fetch\Exception\ResponseTooLargeException;
use App\Service\Outbound\Fetch\Exception\SsrfBlockedException;
use App\Service\Outbound\Fetch\GuardedApiClient;
use App\Service\Outbound\Fetch\IpValidator;
use App\Service\Outbound\Fetch\Model\ApiBudgetModel;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Outbound\Fetch\Model\ProxyConfigModel;
use App\Service\Outbound\Fetch\Model\ResponseSizeLimit;
use App\Service\Outbound\Fetch\UrlGuard;
use App\Tests\Support\FetchWiring;
use App\Tests\Support\GzipBomb;
use App\Tests\Support\PinnedRequestOptions;
use App\Tests\Support\StaticDnsResolver;
use App\Tests\Support\TemporaryUpload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

final class GuardedApiClientTest extends TestCase
{
    private function client(MockHttpClient $http, ?ProxyConfigModel $proxy = null): GuardedApiClient
    {
        $guard = new UrlGuard(
            new StaticDnsResolver([
                'api.example.test' => ['93.184.216.34'],
                'lan.example.test' => ['192.168.1.5'],
                'dual.example.test' => ['2606:2800:220:1:248:1893:25c8:1946', '93.184.216.34'],
            ]),
            new IpValidator(),
        );

        return FetchWiring::guardedApiClient($http, $guard, $proxy);
    }

    public function testAPostSendsJsonPinnedToTheGuardedAddressWithoutFollowingRedirects(): void
    {
        $seenMethod = null;
        $seenUrl = null;
        $seenOptions = [];
        $http = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$seenMethod, &$seenUrl, &$seenOptions) {
                $seenMethod = $method;
                $seenUrl = $url;
                $seenOptions = $options;

                return new MockResponse('{"ok":true}', ['http_code' => Response::HTTP_OK]);
            },
        );

        $response = $this->client($http)->send(
            ApiRequestModel::postJson('https://api.example.test/x', ['a' => 1], ['Authorization' => 'Bearer t']),
        );

        self::assertSame('POST', $seenMethod);
        self::assertSame('https://api.example.test/x', $seenUrl);
        self::assertSame('{"a":1}', $seenOptions['body']);
        self::assertSame(0, $seenOptions['max_redirects']);
        self::assertSame('93.184.216.34', PinnedRequestOptions::addressesOf($seenOptions, 'api.example.test'));
        self::assertIsArray($seenOptions['headers']);
        self::assertContains('Authorization: Bearer t', $seenOptions['headers']);
        self::assertContains('User-Agent: TestAgent/1.0', $seenOptions['headers']);
        self::assertTrue($response->isSuccessful());
        self::assertSame(['ok' => true], $response->json());
    }

    /**
     * @return iterable<string, array{ApiRequestModel, int, int}>
     */
    public static function postsForbiddenOverIpv6(): iterable
    {
        $write = ApiRequestModel::postJson('https://dual.example.test/x', ['a' => 1]);

        yield 'changing nothing keeps failover' => [$write->changingNothing(), Response::HTTP_OK, 2];
        yield 'a write is not sent twice' => [$write, Response::HTTP_FORBIDDEN, 1];
    }

    #[DataProvider('postsForbiddenOverIpv6')]
    public function testAPostKeepsFailoverOnlyWhenItChangesNothing(
        ApiRequestModel $request,
        int $expectedStatus,
        int $expectedRequests,
    ): void {
        $http = $this->forbiddenOverIpv6ThenOk();

        $response = $this->client($http)->send($request);

        self::assertSame($expectedStatus, $response->status);
        self::assertSame($expectedRequests, $http->getRequestsCount());
    }

    public function testTheCallCarriesItsTimeoutsJsonAcceptHeaderAndNoFreshConnect(): void
    {
        $seenOptions = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seenOptions) {
            $seenOptions = $options;

            return new MockResponse('{}');
        });

        $this->client($http)->send(ApiRequestModel::get('https://api.example.test/x'));

        self::assertSame(10.0, $seenOptions['timeout']);
        self::assertSame(20.0, $seenOptions['max_duration']);
        self::assertIsArray($seenOptions['headers']);
        self::assertContains('Accept: application/json', $seenOptions['headers']);
        self::assertIsArray($seenOptions['extra']);
        self::assertIsArray($seenOptions['extra']['curl']);
        self::assertArrayNotHasKey(\CURLOPT_FRESH_CONNECT, $seenOptions['extra']['curl']);
        self::assertArrayNotHasKey('json', $seenOptions);
    }

    public function testAnOrdinaryRequestKeepsItsBudget(): void
    {
        $seenOptions = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seenOptions) {
            $seenOptions = $options;

            return new MockResponse('{}');
        });

        $this->client($http)->send(ApiRequestModel::get('https://api.example.test/x')->waitingUpTo(30.0));

        self::assertSame(30.0, $seenOptions['timeout']);
        self::assertSame(60.0, $seenOptions['max_duration']);
    }

    public function testATransferBudgetSetsBothTimeouts(): void
    {
        $seenOptions = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seenOptions) {
            $seenOptions = $options;

            return new MockResponse('{}');
        });

        $this->client($http)->send(ApiRequestModel::post('https://api.example.test/x')->transferringUpTo(180.0));

        self::assertSame(180.0, $seenOptions['timeout']);
        self::assertSame(180.0, $seenOptions['max_duration']);
    }

    public function testASecondAttemptSendsTheWholeBodyAgain(): void
    {
        $upload = TemporaryUpload::ofSize(1024 * 1024);
        $sentLengths = [];
        $http = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$sentLengths): MockResponse {
                $sentLengths[isset($options['proxy']) ? 'proxied' : 'direct'] = self::countBodyBytes($options['body']);

                return isset($options['proxy'])
                    ? new MockResponse('', ['error' => 'connection refused', 'request_size' => 0])
                    : new MockResponse('{}');
            },
        );
        $proxy = new ProxyConfigModel(ProxyType::Socks5, 'proxy.example.test', 1080, null, null, true);
        $request = ApiRequestModel::postStreamedForm('https://api.example.test/x', $upload->buildForm('A cat'));

        try {
            $this->client($http, $proxy)->send($request);
        } finally {
            $upload->remove();
        }

        $announced = (int) $request->headers['Content-Length'];
        self::assertSame(['proxied' => $announced, 'direct' => $announced], $sentLengths);
    }

    public function testAStreamedFileStaysOutOfMemory(): void
    {
        $upload = TemporaryUpload::ofSize(50 * 1024 * 1024);
        $sentLength = 0;
        $http = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$sentLength): MockResponse {
                $sentLength = self::countBodyBytes($options['body']);

                return new MockResponse('{}');
            },
        );
        $form = $upload->buildForm('A cat');
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        try {
            $this->client($http)->send(ApiRequestModel::postStreamedForm('https://api.example.test/x', $form));
        } finally {
            $upload->remove();
        }

        self::assertLessThan(5 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertGreaterThan(50 * 1024 * 1024, $sentLength);
    }

    private static function countBodyBytes(mixed $body): int
    {
        self::assertInstanceOf(\Closure::class, $body);
        $count = 0;
        while (\is_string($chunk = $body(16372)) && '' !== $chunk) {
            $count += \strlen($chunk);
        }

        return $count;
    }

    public function testABytesRequestSendsItsBodyAndNoJson(): void
    {
        $seenOptions = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seenOptions) {
            $seenOptions = $options;

            return new MockResponse('{}');
        });

        $this->client($http)->send(ApiRequestModel::postBytes('https://api.example.test/x', 'raw-bytes', 'image/png'));

        self::assertSame('raw-bytes', $seenOptions['body']);
        self::assertArrayNotHasKey('json', $seenOptions);
    }

    public function testACallWithinABudgetCarriesItsTimeoutsAndItsSizeLimit(): void
    {
        $seenOptions = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seenOptions) {
            $seenOptions = $options;

            return new MockResponse(str_repeat('a', ResponseSizeLimit::ChapterFile->bytes() + 1));
        });
        $budget = new ApiBudgetModel(1.5, 2.5, ResponseSizeLimit::ChapterFile);

        try {
            $this->client($http)->sendWithin(ApiRequestModel::get('https://api.example.test/x'), $budget);
            self::fail('expected the answer to be refused');
        } catch (ResponseTooLargeException) {
            self::assertSame(1.5, $seenOptions['timeout']);
            self::assertSame(2.5, $seenOptions['max_duration']);
            self::assertSame(0, $seenOptions['max_redirects']);
        }
    }

    public function testTheBodyIsRequestedCompressed(): void
    {
        $seenOptions = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seenOptions) {
            $seenOptions = $options;

            return new MockResponse('{}');
        });

        $this->client($http)->send(ApiRequestModel::get('https://api.example.test/x'));

        self::assertIsArray($seenOptions['headers']);
        self::assertContains('Accept-Encoding: gzip, deflate', $seenOptions['headers']);
    }

    public function testAGzipAnswerIsInflated(): void
    {
        $http = new MockHttpClient(new MockResponse((string) gzencode('{"ok":true}'), [
            'response_headers' => ['content-encoding' => 'gzip'],
        ]));

        $answer = $this->client($http)->send(ApiRequestModel::get('https://api.example.test/x'));

        self::assertSame(['ok' => true], $answer->json());
    }

    public function testAGzipBombIsRefusedAtTheBudgetsLimit(): void
    {
        $bomb = GzipBomb::inflatingTo(ResponseSizeLimit::ChapterFile->bytes() * 100);
        $http = new MockHttpClient(new MockResponse($bomb, [
            'response_headers' => ['content-encoding' => 'gzip'],
        ]));

        $this->expectException(ResponseTooLargeException::class);

        $this->client($http)->sendWithin(
            ApiRequestModel::get('https://api.example.test/x'),
            new ApiBudgetModel(1.5, 2.5, ResponseSizeLimit::ChapterFile),
        );
    }

    public function testAConfiguredEgressProxyCarriesTheCallInsteadOfAnAddressPin(): void
    {
        $seenOptions = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seenOptions) {
            $seenOptions = $options;

            return new MockResponse('{}');
        });
        $proxy = new ProxyConfigModel(ProxyType::Socks5, 'proxy.example.test', 1080, null, null, true);

        $this->client($http, $proxy)->send(ApiRequestModel::get('https://api.example.test/x'));

        self::assertSame('socks5://proxy.example.test:1080', $seenOptions['proxy'] ?? null);
        self::assertArrayNotHasKey('resolve', $seenOptions);
    }

    public function testAnAnswerBeyondTheApiSizeLimitIsRefused(): void
    {
        $oversize = new MockResponse(str_repeat('a', ResponseSizeLimit::Api->bytes() + 1));
        $http = new MockHttpClient($oversize);

        $this->expectException(ResponseTooLargeException::class);

        $this->client($http)->send(ApiRequestModel::get('https://api.example.test/x'));
    }

    public function testATransportFailureBecomesAFetchException(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['error' => 'connection reset']));

        $this->expectException(FetchException::class);

        $this->client($http)->send(ApiRequestModel::get('https://api.example.test/x'));
    }

    public function testAnErrorStatusIsReturnedNotThrown(): void
    {
        $http = new MockHttpClient(new MockResponse(
            '{"error":"AuthenticationRequired"}',
            ['http_code' => Response::HTTP_UNAUTHORIZED],
        ));

        $response = $this->client($http)->send(ApiRequestModel::get('https://api.example.test/x'));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->status);
        self::assertFalse($response->isSuccessful());
        self::assertSame(['error' => 'AuthenticationRequired'], $response->json());
    }

    public function testAPrivateTargetIsRefusedBeforeAnyRequest(): void
    {
        $http = new MockHttpClient(static fn () => self::fail('No request may leave for a private address.'));

        $this->expectException(SsrfBlockedException::class);

        $this->client($http)->send(ApiRequestModel::get('https://lan.example.test/x'));
    }

    public function testANonJsonBodyReadsAsEmpty(): void
    {
        $http = new MockHttpClient(new MockResponse('not json', ['http_code' => Response::HTTP_BAD_GATEWAY]));

        self::assertSame([], $this->client($http)->send(ApiRequestModel::get('https://api.example.test/x'))->json());
    }

    public function testTheAnswerCarriesItsResponseHeaders(): void
    {
        $http = new MockHttpClient(new MockResponse('[]', [
            'http_code' => Response::HTTP_OK,
            'response_headers' => ['Link' => '<https://api.example.test/x?page=2>; rel="next"'],
        ]));

        $response = $this->client($http)->send(ApiRequestModel::get('https://api.example.test/x'));

        self::assertSame('<https://api.example.test/x?page=2>; rel="next"', $response->header('link'));
    }

    public function testARefusedProxiedCallIsSentAgainDirectlyWithinItsBudget(): void
    {
        $seenOptions = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seenOptions) {
            $seenOptions = $options;

            return new MockResponse('{"ok":true}');
        });
        $proxy = new ProxyConfigModel(ProxyType::Socks5, 'proxy.example.test', 1080, null, null, true);
        $budget = new ApiBudgetModel(1.5, 2.5, ResponseSizeLimit::EmbedDescription);

        $response = $this->client($http, $proxy)->sendDirectAfterProxyRefusal(
            ApiRequestModel::postJson('https://api.example.test/x', ['a' => 1]),
            $budget,
        );

        self::assertSame(['ok' => true], $response->json());
        self::assertArrayNotHasKey('proxy', $seenOptions);
        self::assertSame('93.184.216.34', PinnedRequestOptions::addressesOf($seenOptions, 'api.example.test'));
        self::assertSame('{"a":1}', $seenOptions['body'] ?? null);
        self::assertSame(1.5, $seenOptions['timeout'] ?? null);
        self::assertSame(2.5, $seenOptions['max_duration'] ?? null);
        self::assertSame(0, $seenOptions['max_redirects'] ?? null);
    }

    public function testARefusedProxiedCallIsNotSentDirectlyWhenTheProxyForbidsIt(): void
    {
        $http = new MockHttpClient(static fn () => self::fail('No request may leave without the proxy.'));
        $proxy = new ProxyConfigModel(ProxyType::Socks5, 'proxy.example.test', 1080, null, null, false);

        $this->expectException(DirectRouteUnavailableException::class);

        $this->client($http, $proxy)->sendDirectAfterProxyRefusal(
            ApiRequestModel::get('https://api.example.test/x'),
            ApiBudgetModel::standard(),
        );
    }

    public function testADirectRetryToAPrivateTargetIsRefusedBeforeAnyRequest(): void
    {
        $http = new MockHttpClient(static fn () => self::fail('No request may leave for a private address.'));
        $proxy = new ProxyConfigModel(ProxyType::Socks5, 'proxy.example.test', 1080, null, null, true);

        $this->expectException(SsrfBlockedException::class);

        $this->client($http, $proxy)->sendDirectAfterProxyRefusal(
            ApiRequestModel::get('https://lan.example.test/x'),
            ApiBudgetModel::standard(),
        );
    }

    public function testATooManyRequestsAnswerCostsOneRequestOverEveryFamily(): void
    {
        $http = new MockHttpClient(
            static fn (): MockResponse => new MockResponse('{}', ['http_code' => Response::HTTP_TOO_MANY_REQUESTS]),
        );

        $response = $this->client($http)->send(ApiRequestModel::get('https://dual.example.test/x'));

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->status);
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testAProxiedTooManyRequestsAnswerCostsOneRequest(): void
    {
        $http = new MockHttpClient(
            static fn (): MockResponse => new MockResponse('{}', ['http_code' => Response::HTTP_TOO_MANY_REQUESTS]),
        );
        $proxy = new ProxyConfigModel(ProxyType::Socks5, 'p', 1080, null, null);

        $response = $this->client($http, $proxy)->send(ApiRequestModel::get('https://api.example.test/x'));

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->status);
        self::assertSame(1, $http->getRequestsCount());
    }

    #[DataProvider('postsForbiddenOverIpv6')]
    public function testADirectRetryOfAPostKeepsFailoverOnlyWhenItChangesNothing(
        ApiRequestModel $request,
        int $expectedStatus,
        int $expectedRequests,
    ): void {
        $http = $this->forbiddenOverIpv6ThenOk();
        $proxy = new ProxyConfigModel(ProxyType::Socks5, 'proxy.example.test', 1080, null, null, true);

        $response = $this->client($http, $proxy)->sendDirectAfterProxyRefusal($request, ApiBudgetModel::standard());

        self::assertSame($expectedStatus, $response->status);
        self::assertSame($expectedRequests, $http->getRequestsCount());
    }

    private function forbiddenOverIpv6ThenOk(): MockHttpClient
    {
        return FetchWiring::buildDualStackClient(
            'dual.example.test',
            new MockResponse('{}', ['http_code' => Response::HTTP_FORBIDDEN]),
            new MockResponse('{}', ['http_code' => Response::HTTP_OK]),
        );
    }
}
