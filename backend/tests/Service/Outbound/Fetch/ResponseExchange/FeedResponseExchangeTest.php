<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Fetch\ResponseExchange;

use App\Service\Outbound\Fetch\Exception\FeedGoneException;
use App\Service\Outbound\Fetch\Exception\FeedThrottledException;
use App\Service\Outbound\Fetch\Exception\FeedUnreachableException;
use App\Service\Outbound\Fetch\Exception\ResponseTooLargeException;
use App\Service\Outbound\Fetch\Model\FetchAttemptModel;
use App\Service\Outbound\Fetch\Model\ResponseSizeLimit;
use App\Service\Outbound\Fetch\ResponseExchange\FeedResponseExchange;
use App\Tests\Support\CorruptGzip;
use App\Tests\Support\FeedTickets;
use App\Tests\Support\GzipBomb;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class FeedResponseExchangeTest extends TestCase
{
    private function attempt(string $url = 'https://example.com/feed'): FetchAttemptModel
    {
        return FetchAttemptModel::start(1, FeedTickets::of($url, '"v1"', 'Mon, 20 Jul 2026 08:30:00 GMT'));
    }

    private function exchange(string $now = '2026-08-05 12:00:00'): FeedResponseExchange
    {
        return new FeedResponseExchange(new MockClock($now));
    }

    private function respond(MockResponse $mock): ResponseInterface
    {
        return (new MockHttpClient($mock))->request('GET', 'https://example.com/feed');
    }

    public function testATwoHundredAwaitsTheBody(): void
    {
        $step = $this->exchange()->onHeaders(
            $this->respond(new MockResponse('<rss/>', ['http_code' => 200])),
            $this->attempt(),
        );

        self::assertTrue($step->isAwaitingBody());
    }

    public function testAThreeOhOneRedirectsAndIsPermanent(): void
    {
        $step = $this->exchange()->onHeaders(
            $this->respond(new MockResponse('', [
                'http_code' => 301,
                'response_headers' => ['location' => 'https://example.com/moved'],
            ])),
            $this->attempt(),
        );

        self::assertNotNull($step->nextAttempt);
        self::assertSame('https://example.com/moved', $step->nextAttempt->url);
        self::assertTrue($step->nextAttempt->permanentRedirect);
    }

    public function testAThreeOhTwoRedirectsButIsNotPermanent(): void
    {
        $step = $this->exchange()->onHeaders(
            $this->respond(new MockResponse('', [
                'http_code' => 302,
                'response_headers' => ['location' => '/relative'],
            ])),
            $this->attempt(),
        );

        self::assertNotNull($step->nextAttempt);
        self::assertSame('https://example.com/relative', $step->nextAttempt->url);
        self::assertFalse($step->nextAttempt->permanentRedirect);
    }

    /** @return iterable<string, array{int}> */
    public static function otherTemporaryRedirectCodes(): iterable
    {
        yield '303' => [303];
        yield '307' => [307];
    }

    #[DataProvider('otherTemporaryRedirectCodes')]
    public function testOtherRedirectCodesAreNotPermanent(int $statusCode): void
    {
        $step = $this->exchange()->onHeaders(
            $this->respond(new MockResponse('', [
                'http_code' => $statusCode,
                'response_headers' => ['location' => 'https://example.com/moved'],
            ])),
            $this->attempt(),
        );

        self::assertNotNull($step->nextAttempt);
        self::assertFalse($step->nextAttempt->permanentRedirect);
    }

    public function testARedirectWithoutALocationIsUnreachable(): void
    {
        $this->expectException(FeedUnreachableException::class);

        $this->exchange()->onHeaders(
            $this->respond(new MockResponse('', ['http_code' => 302])),
            $this->attempt(),
        );
    }

    public function testAThreeOhFourIsTerminalAndEchoesTheCachingHeaders(): void
    {
        $step = $this->exchange()->onHeaders(
            $this->respond(new MockResponse('', ['http_code' => 304])),
            $this->attempt(),
        );

        self::assertNotNull($step->outcome);
        $response = $step->outcome->responseOrThrow();
        self::assertTrue($response->notModified);
        self::assertSame('"v1"', $response->etag);
        self::assertSame('Mon, 20 Jul 2026 08:30:00 GMT', $response->lastModified);
    }

    public function testAThreeOhFourToAnUnconditionalRequestIsAnEmptyFetch(): void
    {
        $step = $this->exchange()->onHeaders(
            $this->respond(new MockResponse('', ['http_code' => 304])),
            FetchAttemptModel::start(1, FeedTickets::of('https://example.com/feed')),
        );

        self::assertNotNull($step->outcome);
        $response = $step->outcome->responseOrThrow();
        self::assertFalse($response->notModified);
        self::assertSame('', $response->modifiedBody());
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function singleCachingHeaders(): iterable
    {
        yield 'an ETag only' => ['"v1"', null];
        yield 'a Last-Modified only' => [null, 'Mon, 20 Jul 2026 08:30:00 GMT'];
    }

    #[DataProvider('singleCachingHeaders')]
    public function testAThreeOhFourToATicketCarryingOnlyOneCachingHeaderIsStillNotModified(
        ?string $etag,
        ?string $lastModified,
    ): void {
        $step = $this->exchange()->onHeaders(
            $this->respond(new MockResponse('', ['http_code' => 304])),
            FetchAttemptModel::start(1, FeedTickets::of('https://example.com/feed', $etag, $lastModified)),
        );

        self::assertNotNull($step->outcome);
        $response = $step->outcome->responseOrThrow();
        self::assertTrue($response->notModified);
    }

    public function testAFourTenIsGone(): void
    {
        $this->expectException(FeedGoneException::class);

        $this->exchange()->onHeaders(
            $this->respond(new MockResponse('', ['http_code' => 410])),
            $this->attempt(),
        );
    }

    /**
     * @return iterable<string, array{string|null, int|null}>
     */
    public static function retryAfterHeaders(): iterable
    {
        yield 'a delay in seconds' => ['90', 90];
        // RFC 9110 allows the date the door reopens instead of a delay.
        yield 'the date it reopens' => ['Wed, 05 Aug 2026 12:02:30 GMT', 150];
        yield 'a date already past' => ['Wed, 05 Aug 2026 11:59:00 GMT', null];
        yield 'an absurd delay, clamped later' => ['9999999999', 9999999999];
        yield 'no header at all' => [null, null];
        yield 'something unparseable' => ['soon-ish', null];
    }

    #[DataProvider('retryAfterHeaders')]
    public function testAFourTwentyNineIsThrottledAndReadsTheDelayItWasGiven(
        ?string $retryAfter,
        ?int $expectedSeconds,
    ): void {
        $headers = null === $retryAfter ? [] : ['response_headers' => ['retry-after' => $retryAfter]];

        try {
            $this->exchange()->onHeaders(
                $this->respond(new MockResponse('', ['http_code' => 429] + $headers)),
                $this->attempt(),
            );
            self::fail('Expected a FeedThrottledException.');
        } catch (FeedThrottledException $exception) {
            self::assertSame($expectedSeconds, $exception->retryAfterSeconds);
        }
    }

    public function testAThrottleNamesTheUrlThatAnsweredAfterARedirect(): void
    {
        try {
            $this->exchange()->onHeaders(
                $this->respond(new MockResponse('', ['http_code' => Response::HTTP_TOO_MANY_REQUESTS])),
                $this->attempt()->followedTo('https://target.example.org/feed', false),
            );
            self::fail('Expected a FeedThrottledException.');
        } catch (FeedThrottledException $exception) {
            self::assertSame('https://target.example.org/feed', $exception->answeringUrl);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function namedEnds(): iterable
    {
        yield 'a delay in seconds' => ['120'];
        yield 'the date it reopens' => ['Wed, 05 Aug 2026 12:02:00 GMT'];
    }

    #[DataProvider('namedEnds')]
    public function testAnOutageThatNamesItsEndIsAThrottle(string $retryAfter): void
    {
        try {
            $this->exchange()->onHeaders(
                $this->respond(new MockResponse('', [
                    'http_code' => Response::HTTP_SERVICE_UNAVAILABLE,
                    'response_headers' => ['retry-after' => $retryAfter],
                ])),
                $this->attempt(),
            );
            self::fail('Expected a FeedThrottledException.');
        } catch (FeedThrottledException $exception) {
            self::assertSame(120, $exception->retryAfterSeconds);
            self::assertStringEndsWith('HTTP 503', $exception->getMessage());
        }
    }

    public function testAnOutageThatEndsInExactlyAMinuteIsAThrottle(): void
    {
        try {
            $this->exchange()->onHeaders(
                $this->respond(new MockResponse('', [
                    'http_code' => Response::HTTP_SERVICE_UNAVAILABLE,
                    'response_headers' => ['retry-after' => '60'],
                ])),
                $this->attempt(),
            );
            self::fail('Expected a FeedThrottledException.');
        } catch (FeedThrottledException $exception) {
            self::assertSame(60, $exception->retryAfterSeconds);
        }
    }

    /** @return iterable<string, array{string|null}> */
    public static function unusableEnds(): iterable
    {
        yield 'no header at all' => [null];
        yield 'no wait at all' => ['0'];
        yield 'just under a minute' => ['59'];
        yield 'something unparseable' => ['soon'];
        yield 'a date already past' => ['Wed, 05 Aug 2026 11:59:00 GMT'];
    }

    #[DataProvider('unusableEnds')]
    public function testAnOutageWithNoUsableEndIsAFailure(?string $retryAfter): void
    {
        $headers = null === $retryAfter ? [] : ['response_headers' => ['retry-after' => $retryAfter]];

        try {
            $this->exchange()->onHeaders(
                $this->respond(new MockResponse(
                    '',
                    ['http_code' => Response::HTTP_SERVICE_UNAVAILABLE] + $headers,
                )),
                $this->attempt(),
            );
            self::fail('Expected a FeedUnreachableException.');
        } catch (FeedUnreachableException $exception) {
            self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $exception->statusCode);
        }
    }

    public function testAThreeHundredIsUnreachableRatherThanFollowed(): void
    {
        $this->expectException(FeedUnreachableException::class);
        $this->expectExceptionMessageMatches('#^https://example\.com/feed: HTTP 300$#');

        $this->exchange()->onHeaders(
            $this->respond(new MockResponse('', [
                'http_code' => 300,
                'response_headers' => ['location' => 'https://example.com/moved'],
            ])),
            $this->attempt(),
        );
    }

    public function testAFiveHundredIsUnreachable(): void
    {
        $this->expectException(FeedUnreachableException::class);
        $this->expectExceptionMessageMatches('#^https://example\.com/feed: HTTP 500$#');

        $this->exchange()->onHeaders(
            $this->respond(new MockResponse('', ['http_code' => 500])),
            $this->attempt(),
        );
    }

    public function testTheBodyPhaseBuildsAFetchedResponse(): void
    {
        $response = $this->respond(new MockResponse('<rss/>', [
            'http_code' => 200,
            'response_headers' => ['etag' => '"v2"', 'last-modified' => 'Tue, 21 Jul 2026 08:30:00 GMT'],
        ]));

        $fetched = $this->exchange()->onBody($response, $this->attempt())->responseOrThrow();

        self::assertFalse($fetched->notModified);
        self::assertSame('<rss/>', $fetched->modifiedBody());
        self::assertSame('"v2"', $fetched->etag);
        self::assertSame('Tue, 21 Jul 2026 08:30:00 GMT', $fetched->lastModified);
        self::assertSame('https://example.com/feed', $fetched->finalUrl);
    }

    public function testAFetchedAnswerSaysHowLongItStaysFresh(): void
    {
        $response = $this->respond(new MockResponse('<rss/>', [
            'http_code' => Response::HTTP_OK,
            'response_headers' => ['cache-control' => 'max-age=900'],
        ]));

        $fetched = $this->exchange()->onBody($response, $this->attempt())->responseOrThrow();

        self::assertSame(900, $fetched->freshForSeconds);
    }

    public function testANotModifiedAnswerSaysHowLongItStaysFresh(): void
    {
        $step = $this->exchange()->onHeaders(
            $this->respond(new MockResponse('', [
                'http_code' => Response::HTTP_NOT_MODIFIED,
                'response_headers' => ['cache-control' => 'max-age=900'],
            ])),
            $this->attempt(),
        );

        self::assertNotNull($step->outcome);
        self::assertSame(900, $step->outcome->responseOrThrow()->freshForSeconds);
    }

    public function testAnExpiryWithoutADateCountsFromTheClock(): void
    {
        $response = $this->respond(new MockResponse('<rss/>', [
            'http_code' => Response::HTTP_OK,
            'response_headers' => ['expires' => 'Wed, 05 Aug 2026 12:10:00 GMT'],
        ]));

        $fetched = $this->exchange()->onBody($response, $this->attempt())->responseOrThrow();

        self::assertSame(600, $fetched->freshForSeconds);
    }

    public function testABodyOverTheSizeCapIsRejected(): void
    {
        $oversized = new MockResponse(str_repeat('x', ResponseSizeLimit::Feed->bytes() + 1), ['http_code' => 200]);

        $this->expectException(ResponseTooLargeException::class);

        $this->exchange()->onBody(
            $this->respond($oversized),
            $this->attempt(),
        );
    }

    public function testAGzipFeedLandsAsItsXml(): void
    {
        $response = $this->respond(new MockResponse((string) gzencode('<rss/>'), [
            'http_code' => 200,
            'response_headers' => ['content-encoding' => 'gzip', 'etag' => '"v2"'],
        ]));

        $fetched = $this->exchange()->onBody($response, $this->attempt())->responseOrThrow();

        self::assertSame('<rss/>', $fetched->modifiedBody());
        self::assertSame('"v2"', $fetched->etag);
    }

    public function testAGzipBombIsRejectedAtTheFeedLimit(): void
    {
        $bomb = new MockResponse(GzipBomb::inflatingTo(ResponseSizeLimit::Feed->bytes() + 1_000_000), [
            'http_code' => 200,
            'response_headers' => ['content-encoding' => 'gzip'],
        ]);

        $this->expectException(ResponseTooLargeException::class);
        $this->expectExceptionMessage('https://example.com/feed: the response is larger than the 20 MB limit');

        $this->exchange()->onBody($this->respond($bomb), $this->attempt());
    }

    public function testACorruptGzipFeedIsUnreachable(): void
    {
        $corrupt = new MockResponse(CorruptGzip::bytes(), [
            'http_code' => 200,
            'response_headers' => ['content-encoding' => 'gzip'],
        ]);

        $this->expectException(FeedUnreachableException::class);
        $this->expectExceptionMessage('https://example.com/feed: corrupt gzip body');

        $this->exchange()->onBody($this->respond($corrupt), $this->attempt());
    }

    public function testARedirectPastTheCapIsUnreachable(): void
    {
        $attempt = $this->attempt();
        for ($hop = 0; $hop < FetchAttemptModel::MAX_REDIRECTS; ++$hop) {
            $attempt = $attempt->followedTo('https://example.com/hop-' . $hop, false);
        }

        $this->expectException(FeedUnreachableException::class);
        $this->expectExceptionMessage('https://example.com/feed: more than 5 redirects');

        $this->exchange()->onHeaders(
            $this->respond(new MockResponse('', [
                'http_code' => 302,
                'response_headers' => ['location' => 'https://example.com/moved'],
            ])),
            $attempt,
        );
    }
}
