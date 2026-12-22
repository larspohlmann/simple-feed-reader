<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Fetch;

use App\Enum\ProxyType;
use App\Service\Foundation\Crypto\Exception\SecretUnreadableException;
use App\Service\Outbound\Fetch\AnswerSettler\PassThroughSettler;
use App\Service\Outbound\Fetch\ConcurrentRequestEngine;
use App\Service\Outbound\Fetch\EgressProxySource\EgressProxySourceInterface;
use App\Service\Outbound\Fetch\Exception\FeedUnreachableException;
use App\Service\Outbound\Fetch\Exception\ResponseTooLargeException;
use App\Service\Outbound\Fetch\IpValidator;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Outbound\Fetch\Model\FetchOutcomeModel;
use App\Service\Outbound\Fetch\Model\ProxyConfigModel;
use App\Service\Outbound\Fetch\Model\RequestTicketModel;
use App\Service\Outbound\Fetch\Model\ResponseSizeLimit;
use App\Service\Outbound\Fetch\ResponseExchange\FeedResponseExchange;
use App\Service\Outbound\Fetch\UrlGuard;
use App\Tests\Support\FeedTickets;
use App\Tests\Support\FetchWiring;
use App\Tests\Support\FixedKeySlot;
use App\Tests\Support\GzipBomb;
use App\Tests\Support\RoutedHttpClient;
use App\Tests\Support\ScriptedSettler;
use App\Tests\Support\StaticDnsResolver;
use App\Tests\Support\StreamTimeoutRecordingClient;
use App\Tests\Support\TaggedItemOf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ConcurrentRequestEngineTest extends TestCase
{
    private const string API = 'https://api.example.test/timeline';
    private const string OTHER = 'https://other.example.test/timeline';
    private const string SECOND = 'https://other.example.test/second';
    private const string DUAL = 'https://dual.example.test/timeline';
    private const string FEED = 'https://other.example.test/feed';
    private const string IPV6 = '2a02:2e0:3fe:1001:7777:772e:2:85';
    private const string IPV4 = '193.99.144.85';

    private static function guard(): UrlGuard
    {
        return new UrlGuard(new StaticDnsResolver([
            'api.example.test' => ['93.184.216.34'],
            'other.example.test' => ['93.184.216.35'],
            'dual.example.test' => [self::IPV6, self::IPV4],
        ]), new IpValidator());
    }

    private function engine(HttpClientInterface $client, ?ProxyConfigModel $proxy = null): ConcurrentRequestEngine
    {
        return FetchWiring::requestEngine($client, self::guard(), FetchWiring::egressProxy($proxy));
    }

    private function engineWithUnreadableProxy(HttpClientInterface $client): ConcurrentRequestEngine
    {
        $egressProxySource = $this->createStub(EgressProxySourceInterface::class);
        $egressProxySource->method('egressProxy')->willThrowException(
            new SecretUnreadableException('The stored secret failed its integrity check.'),
        );

        return FetchWiring::requestEngine($client, self::guard(), $egressProxySource);
    }

    private static function ticket(
        string $url = self::API,
        string $slotName = 'account-1',
        int $capacity = 3,
    ): RequestTicketModel {
        return RequestTicketModel::api(
            ApiRequestModel::get($url, ['Authorization' => 'Bearer jwt-1']),
            [new FixedKeySlot($slotName, $capacity)],
        );
    }

    private function onlyAnswer(HttpClientInterface $client, string $url = self::API): FetchOutcomeModel
    {
        return self::outcomeOf($this->engine($client), self::ticket($url));
    }

    private static function outcomeOf(ConcurrentRequestEngine $engine, RequestTicketModel $ticket): FetchOutcomeModel
    {
        return iterator_to_array($engine->sendAll([1 => $ticket], new PassThroughSettler()))[1];
    }

    public function testARequestGoesOutWithTheStandardTimeouts(): void
    {
        $seenOptions = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seenOptions) {
            $seenOptions = $options;

            return new MockResponse('{}');
        });

        $this->onlyAnswer($client);

        self::assertSame(10.0, $seenOptions['timeout']);
        self::assertSame(20.0, $seenOptions['max_duration']);
    }

    public function testAPatientRequestGoesOutWithItsOwnTimeouts(): void
    {
        $seenOptions = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seenOptions) {
            $seenOptions = $options;

            return new MockResponse('{}');
        });
        $patient = RequestTicketModel::api(
            ApiRequestModel::get(self::API)->waitingUpTo(25.0),
            [new FixedKeySlot('account-1', 3)],
        );

        self::outcomeOf($this->engine($client), $patient);

        self::assertSame(25.0, $seenOptions['timeout']);
        self::assertSame(50.0, $seenOptions['max_duration']);
    }

    public function testATransferringRequestGoesOutWithItsTransferBudget(): void
    {
        $seenOptions = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seenOptions) {
            $seenOptions = $options;

            return new MockResponse('{}');
        });
        $transfer = RequestTicketModel::api(
            ApiRequestModel::get(self::API)->transferringUpTo(180.0),
            [new FixedKeySlot('account-1', 3)],
        );

        self::outcomeOf($this->engine($client), $transfer);

        self::assertSame(180.0, $seenOptions['timeout']);
        self::assertSame(180.0, $seenOptions['max_duration']);
    }

    public function testTheStreamWaitsAsLongAsItsMostPatientRequest(): void
    {
        $client = new StreamTimeoutRecordingClient(new MockHttpClient(
            static fn (): MockResponse => new MockResponse('{}'),
        ));
        $patient = RequestTicketModel::api(
            ApiRequestModel::get(self::OTHER)->waitingUpTo(25.0),
            [new FixedKeySlot('account-2', 3)],
        );

        $tickets = [1 => self::ticket(), 2 => $patient];
        iterator_to_array($this->engine($client)->sendAll($tickets, new PassThroughSettler()));

        self::assertSame([25.0, 25.0], $client->streamTimeouts);
    }

    public function testTheStreamWaitsTheStandardTimeForStandardRequests(): void
    {
        $client = new StreamTimeoutRecordingClient(new MockHttpClient(
            static fn (): MockResponse => new MockResponse('{}'),
        ));

        $this->onlyAnswer($client);

        self::assertSame([10.0], $client->streamTimeouts);
    }

    public function testAnErrorStatusIsAnAnswerWithItsBodyAndHeaders(): void
    {
        $client = new MockHttpClient([new MockResponse('{"error":"RateLimitExceeded"}', [
            'http_code' => Response::HTTP_TOO_MANY_REQUESTS,
            'response_headers' => ['Retry-After' => '120'],
        ])]);

        $answer = $this->onlyAnswer($client)->answerOrThrow();

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $answer->status);
        self::assertSame('{"error":"RateLimitExceeded"}', $answer->body);
        self::assertSame('120', $answer->header('retry-after'));
    }

    public function testARedirectIsAnAnswerAndNeverFollowed(): void
    {
        $http = new RoutedHttpClient(['GET ' . self::API => new MockResponse('', [
            'http_code' => Response::HTTP_FOUND,
            'response_headers' => ['Location' => self::OTHER],
        ])]);

        $answer = $this->onlyAnswer($http->client())->answerOrThrow();

        self::assertSame(Response::HTTP_FOUND, $answer->status);
        self::assertSame([self::API], $http->requestedUrls());
    }

    public function testAnErrorStatusIsAskedAgainOverTheNextFamily(): void
    {
        $client = FetchWiring::buildDualStackClient(
            'dual.example.test',
            new MockResponse('{}', ['http_code' => Response::HTTP_SERVICE_UNAVAILABLE]),
            new MockResponse('{"feed":[]}'),
        );

        $answer = $this->onlyAnswer($client, self::DUAL)->answerOrThrow();

        self::assertSame(Response::HTTP_OK, $answer->status);
    }

    public function testTheLastFamilysErrorStatusStandsAsTheAnswer(): void
    {
        /** @var list<string> $pins */
        $pins = [];
        $respond = static function (string $method, string $url, array $options) use (&$pins): MockResponse {
            /** @var array<string, string> $resolve */
            $resolve = $options['resolve'];
            $pins[] = $resolve['dual.example.test'];

            return new MockResponse('{"error":"InvalidToken"}', ['http_code' => Response::HTTP_UNAUTHORIZED]);
        };

        $answer = $this->onlyAnswer(new MockHttpClient($respond), self::DUAL)->answerOrThrow();

        self::assertSame(Response::HTTP_UNAUTHORIZED, $answer->status);
        self::assertSame('{"error":"InvalidToken"}', $answer->body);
        self::assertSame([self::IPV6 . ',' . self::IPV4, self::IPV4, self::IPV6], $pins);
    }

    public function testAMissingResourceIsNotAskedAgain(): void
    {
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('{}', ['http_code' => Response::HTTP_NOT_FOUND]);
        });

        self::assertSame(Response::HTTP_NOT_FOUND, $this->onlyAnswer($client, self::DUAL)->answerOrThrow()->status);
        self::assertSame(1, $requests);
    }

    public function testAProxiedRefusalIsAskedOnceDirectly(): void
    {
        /** @var list<bool> $proxied */
        $proxied = [];
        $respond = static function (string $method, string $url, array $options) use (&$proxied): MockResponse {
            $proxied[] = isset($options['proxy']);

            return isset($options['proxy'])
                ? new MockResponse('', ['http_code' => Response::HTTP_FORBIDDEN])
                : new MockResponse('[]');
        };
        $engine = $this->engine(
            new MockHttpClient($respond),
            new ProxyConfigModel(ProxyType::Socks5, 'p', 1080, null, null),
        );

        $answer = self::outcomeOf($engine, self::ticket())->answerOrThrow();

        self::assertSame(Response::HTTP_OK, $answer->status);
        self::assertSame([true, false], $proxied);
    }

    public function testAProxiedRefusalStandsWhenDirectFallbackIsOff(): void
    {
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('', ['http_code' => Response::HTTP_FORBIDDEN]);
        });
        $engine = $this->engine($client, new ProxyConfigModel(ProxyType::Socks5, 'p', 1080, null, null, false));

        $answer = self::outcomeOf($engine, self::ticket())->answerOrThrow();

        self::assertSame(Response::HTTP_FORBIDDEN, $answer->status);
        self::assertSame(1, $requests);
    }

    public function testAProxiedResetIsAskedOnceDirectly(): void
    {
        /** @var list<bool> $proxied */
        $proxied = [];
        $respond = static function (string $method, string $url, array $options) use (&$proxied): MockResponse {
            $proxied[] = isset($options['proxy']);

            return isset($options['proxy'])
                ? new MockResponse('', ['error' => 'Connection reset by peer'])
                : new MockResponse('[]');
        };
        $engine = $this->engine(
            new MockHttpClient($respond),
            new ProxyConfigModel(ProxyType::Socks5, 'p', 1080, null, null),
        );

        $answer = self::outcomeOf($engine, self::ticket())->answerOrThrow();

        self::assertSame(Response::HTTP_OK, $answer->status);
        self::assertSame([true, false], $proxied);
    }

    public function testSendsTheTicketsMethodHeadersAndJsonBody(): void
    {
        $http = new RoutedHttpClient(['POST ' . self::API => new MockResponse('{}')]);
        $request = ApiRequestModel::postJson(
            self::API,
            ['identifier' => 'did:plc:alice'],
            ['Authorization' => 'Bearer jwt-1'],
        );
        $ticket = RequestTicketModel::api($request, [new FixedKeySlot('account-1', 3)]);

        $outcome = self::outcomeOf($this->engine($http->client()), $ticket);

        self::assertNull($outcome->failure());
        self::assertSame('{"identifier":"did:plc:alice"}', $http->requests[0]['body']);
        self::assertContains('Accept: application/json', $http->requests[0]['headers']);
        self::assertContains('Authorization: Bearer jwt-1', $http->requests[0]['headers']);
        self::assertContains('User-Agent: TestAgent/1.0', $http->requests[0]['headers']);
    }

    public function testAGetSendsNoBody(): void
    {
        $http = new RoutedHttpClient(['GET ' . self::API => new MockResponse('{}')]);

        $this->onlyAnswer($http->client());

        self::assertSame('', $http->requests[0]['body']);
        self::assertNotContains('Content-Type: application/json', $http->requests[0]['headers']);
    }

    public function testATicketCannotOverrideTheHeadersTheEngineOwns(): void
    {
        $http = new RoutedHttpClient(['GET ' . self::API => new MockResponse('{}')]);
        $ticket = RequestTicketModel::api(ApiRequestModel::get(self::API, [
            'accept-encoding' => 'gzip',
            'User-Agent' => 'Spoofed/1.0',
            'Accept' => 'text/html',
            'Authorization' => 'Bearer jwt-1',
        ]), [new FixedKeySlot('account-1', 3)]);

        $outcome = self::outcomeOf($this->engine($http->client()), $ticket);

        self::assertNull($outcome->failure());
        $sent = $http->requests[0]['headers'];
        self::assertContains('Accept-Encoding: gzip, deflate', $sent);
        self::assertContains('User-Agent: TestAgent/1.0', $sent);
        self::assertContains('Accept: application/json', $sent);
        self::assertContains('Authorization: Bearer jwt-1', $sent);
        self::assertNotContains('accept-encoding: gzip', $sent);
        self::assertNotContains('User-Agent: Spoofed/1.0', $sent);
        self::assertNotContains('Accept: text/html', $sent);
    }

    public function testAFixedKeySlotCapsItsRequestsWhateverTheirHost(): void
    {
        $inFlight = 0;
        $peak = 0;
        $client = new MockHttpClient(static function () use (&$inFlight, &$peak): MockResponse {
            ++$inFlight;
            $peak = max($peak, $inFlight);
            $body = (static function () use (&$inFlight): \Generator {
                yield '{}';
                --$inFlight;
            })();

            return new MockResponse($body);
        });

        $outcomes = iterator_to_array($this->engine($client)->sendAll([
            1 => self::ticket(self::API, 'account-1', 1),
            2 => self::ticket(self::OTHER, 'account-1', 1),
            3 => self::ticket(self::API, 'account-1', 1),
        ], new PassThroughSettler()));

        self::assertCount(3, $outcomes);
        self::assertSame(1, $peak);
    }

    public function testATicketGoesOutOnlyWhileEverySlotItNamesHasRoom(): void
    {
        $inFlight = 0;
        $peak = 0;
        $client = new MockHttpClient(static function () use (&$inFlight, &$peak): MockResponse {
            ++$inFlight;
            $peak = max($peak, $inFlight);
            $body = (static function () use (&$inFlight): \Generator {
                yield '{}';
                --$inFlight;
            })();

            return new MockResponse($body);
        });
        $onTheSharedServer = static fn (string $account): RequestTicketModel => RequestTicketModel::api(
            ApiRequestModel::get(self::API),
            [new FixedKeySlot($account, 3), new FixedKeySlot('server', 1)],
        );

        $outcomes = iterator_to_array($this->engine($client)->sendAll([
            1 => $onTheSharedServer('account-1'),
            2 => $onTheSharedServer('account-2'),
            3 => $onTheSharedServer('account-3'),
        ], new PassThroughSettler()));

        self::assertCount(3, $outcomes, 'every slot a ticket held is released when it retires');
        self::assertSame(1, $peak, 'three accounts with room share one full server slot');
    }

    public function testAWithheldTicketGoesNowhereAndIsSettledLikeAnyOther(): void
    {
        $http = new RoutedHttpClient(['GET ' . self::API => new MockResponse('{}')]);
        $settler = new ScriptedSettler(refused: [1]);

        $outcomes = iterator_to_array($this->engine($http->client())->sendAll(
            [1 => self::ticket(self::OTHER, 'account-2'), 2 => self::ticket(self::API)],
            $settler,
        ));

        self::assertTrue($outcomes[1]->isWithheld());
        self::assertFalse($outcomes[2]->isWithheld());
        self::assertSame([self::API], $http->requestedUrls());
        self::assertSame([1, 2], $settler->settled);
    }

    public function testTheSettlerDecidesWhenAParkedTicketWouldGoOut(): void
    {
        $settler = new ScriptedSettler();
        $http = new RoutedHttpClient(['GET ' . self::API => new MockResponse('{}')]);

        $outcomes = [];
        $sending = $this->engine($http->client())->sendAll(
            [1 => self::ticket(capacity: 1), 2 => self::ticket(capacity: 1)],
            $settler,
        );
        foreach ($sending as $key => $outcome) {
            $outcomes[$key] = $outcome;
            $settler->openings = 0;
        }

        self::assertFalse($outcomes[1]->isWithheld());
        self::assertTrue($outcomes[2]->isWithheld());
        self::assertCount(1, $http->requests);
    }

    public function testATicketAlreadyOnTheWireIsAskedAgainWithoutTheSettler(): void
    {
        $settler = new ScriptedSettler();
        $client = FetchWiring::buildDualStackClient(
            'dual.example.test',
            new MockResponse('{}', ['http_code' => Response::HTTP_SERVICE_UNAVAILABLE]),
            new MockResponse('{"feed":[]}'),
        );

        $outcomes = iterator_to_array(
            $this->engine($client)->sendAll([1 => self::ticket(self::DUAL)], $settler),
        );

        self::assertSame(Response::HTTP_OK, $outcomes[1]->answerOrThrow()->status);
        self::assertSame([1], $settler->asked);
    }

    public function testAFollowUpGoesOutUnderItsKeyAndOnlyItsOutcomeIsYielded(): void
    {
        $http = new RoutedHttpClient([
            'GET ' . self::API => new MockResponse('{"first":true}'),
            'GET ' . self::OTHER => new MockResponse('{"second":true}'),
        ]);
        $settler = new ScriptedSettler();
        $settler->followUpWith(1, self::ticket(self::OTHER));

        $outcomes = iterator_to_array($this->engine($http->client())->sendAll([1 => self::ticket()], $settler));

        self::assertSame([1], array_keys($outcomes));
        self::assertSame('{"second":true}', $outcomes[1]->answerOrThrow()->body);
        self::assertSame([self::API, self::OTHER], $http->requestedUrls());
        self::assertSame([1, 1], $settler->settled);
    }

    public function testTheSettlerIsAskedAboutAFollowUp(): void
    {
        $http = new RoutedHttpClient([
            'GET ' . self::API => new MockResponse('{}'),
            'GET ' . self::OTHER => new MockResponse('{}'),
        ]);
        $settler = new ScriptedSettler();
        $settler->followUpWith(1, self::ticket(self::OTHER));

        iterator_to_array($this->engine($http->client())->sendAll([1 => self::ticket()], $settler));

        self::assertSame([1, 1], $settler->asked);
    }

    public function testARefusedFollowUpIsSettledAsWithheld(): void
    {
        $http = new RoutedHttpClient(['GET ' . self::API => new MockResponse('{}')]);
        $settler = new ScriptedSettler(openings: 1);
        $settler->followUpWith(1, self::ticket(self::OTHER));

        $outcomes = iterator_to_array($this->engine($http->client())->sendAll([1 => self::ticket()], $settler));

        self::assertTrue($outcomes[1]->isWithheld());
        self::assertSame([self::API], $http->requestedUrls());
    }

    public function testAFollowUpGoesAheadOfUnstartedTicketsWithoutDrawingOnTheirSource(): void
    {
        $http = new RoutedHttpClient([
            'GET ' . self::API => new MockResponse('{}'),
            'GET ' . self::OTHER => new MockResponse('{}'),
            'GET ' . self::SECOND => new MockResponse('{}'),
        ]);
        /** @var list<int> $pulled */
        $pulled = [];
        $tickets = (static function () use (&$pulled): \Generator {
            $pulled[] = 1;
            yield 1 => self::ticket();
            $pulled[] = 2;
            yield 2 => self::ticket(self::SECOND);
        })();
        $settler = new ScriptedSettler();
        $settler->followUpWith(1, self::ticket(self::OTHER));
        $engine = FetchWiring::requestEngine($http->client(), self::guard(), FetchWiring::egressProxy(null), 1);

        $sending = $engine->sendAll($tickets, $settler);

        self::assertSame(1, $sending->key());
        self::assertSame([1], $pulled, 'the follow-up never drew on the ticket source');
        self::assertSame([self::API, self::OTHER], $http->requestedUrls(), 'it went ahead of the unstarted ticket');
    }

    public function testEveryFailureOfAnUnreadableProxyIsSettled(): void
    {
        $settler = new ScriptedSettler();

        $outcomes = iterator_to_array($this->engineWithUnreadableProxy(new MockHttpClient())->sendAll(
            [1 => self::ticket(), 2 => self::ticket(self::OTHER)],
            $settler,
        ));

        self::assertInstanceOf(FeedUnreachableException::class, $outcomes[1]->failure());
        self::assertInstanceOf(FeedUnreachableException::class, $outcomes[2]->failure());
        self::assertSame([1, 2], $settler->settled);
    }

    public function testAFollowUpForAnUnreadableProxyFailureIsALogicError(): void
    {
        $settler = new ScriptedSettler();
        $settler->followUpWith(1, self::ticket(self::OTHER));

        $engine = $this->engineWithUnreadableProxy(new MockHttpClient());

        $this->expectException(\LogicException::class);

        iterator_to_array($engine->sendAll([1 => self::ticket()], $settler));
    }

    public function testAnOversizedAnswerFailsAtTheApiLimit(): void
    {
        $client = new MockHttpClient([new MockResponse(str_repeat('x', ResponseSizeLimit::Api->bytes() + 1))]);

        self::assertInstanceOf(ResponseTooLargeException::class, $this->onlyAnswer($client)->failure());
    }

    public function testAGzipAnswerLandsInflated(): void
    {
        $client = new MockHttpClient([new MockResponse((string) gzencode('{"ok":true}'), [
            'response_headers' => ['content-encoding' => 'gzip'],
        ])]);

        self::assertSame('{"ok":true}', $this->onlyAnswer($client)->answerOrThrow()->body);
    }

    public function testAGzipBombFailsAtTheApiLimit(): void
    {
        $client = new MockHttpClient([new MockResponse(GzipBomb::inflatingTo(ResponseSizeLimit::Api->bytes() * 10), [
            'response_headers' => ['content-encoding' => 'gzip'],
        ])]);

        self::assertInstanceOf(ResponseTooLargeException::class, $this->onlyAnswer($client)->failure());
    }

    public function testATicketNoExchangeReadsFailsAloneAndTheOthersStillLand(): void
    {
        $http = new RoutedHttpClient([
            'GET ' . self::API => new MockResponse('{}'),
            'GET ' . self::FEED => new MockResponse('<rss/>', ['response_headers' => ['Content-Type' => 'text/xml']]),
        ]);
        $feedOnly = new ServiceLocator([
            TaggedItemOf::index(FeedResponseExchange::class)
                => static fn (): FeedResponseExchange => new FeedResponseExchange(
                    new MockClock(),
                ),
        ]);
        $engine = new ConcurrentRequestEngine(
            $http->client(),
            self::guard(),
            FetchWiring::egressProxy(null),
            FetchWiring::retryPolicy(self::guard()),
            $feedOnly,
            4,
            'TestAgent/1.0',
        );

        $outcomes = iterator_to_array($engine->sendAll(
            [1 => self::ticket(), 2 => FeedTickets::of(self::FEED)],
            new PassThroughSettler(),
        ));

        self::assertInstanceOf(FeedUnreachableException::class, $outcomes[1]->failure());
        self::assertNull($outcomes[2]->failure());
    }

    public function testATooManyRequestsAnswerIsNotAskedAgainOverTheNextFamily(): void
    {
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('{}', ['http_code' => Response::HTTP_TOO_MANY_REQUESTS]);
        });

        $answer = $this->onlyAnswer($client, self::DUAL)->answerOrThrow();

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $answer->status);
        self::assertSame(1, $requests);
    }

    /**
     * @return iterable<string, array{ApiRequestModel, int}>
     */
    public static function postsAnsweredWithAnErrorStatus(): iterable
    {
        $write = ApiRequestModel::postJson(self::DUAL, ['a' => 1]);

        yield 'a write is not asked again' => [$write, 1];
        yield 'changing nothing is asked over every family' => [$write->changingNothing(), 3];
    }

    #[DataProvider('postsAnsweredWithAnErrorStatus')]
    public function testAPostIsAskedAgainOverTheNextFamilyOnlyWhenItChangesNothing(
        ApiRequestModel $request,
        int $expectedRequests,
    ): void {
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('{}', ['http_code' => Response::HTTP_SERVICE_UNAVAILABLE]);
        });
        $ticket = RequestTicketModel::api($request, [new FixedKeySlot('account-1', 3)]);

        $answer = self::outcomeOf($this->engine($client), $ticket)->answerOrThrow();

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $answer->status);
        self::assertSame($expectedRequests, $requests);
    }

    public function testAProxiedTooManyRequestsAnswerIsNotAskedAgainDirectly(): void
    {
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('{}', ['http_code' => Response::HTTP_TOO_MANY_REQUESTS]);
        });
        $engine = $this->engine($client, new ProxyConfigModel(ProxyType::Socks5, 'p', 1080, null, null));

        $answer = self::outcomeOf($engine, self::ticket())->answerOrThrow();

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $answer->status);
        self::assertSame(1, $requests);
    }
}
