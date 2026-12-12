<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\LinkCard\FederatedLinkSource;

use App\Service\Content\LinkCard\FederatedLinkSource\ActivityPubLinkSource;
use App\Service\Outbound\Fetch\GuardedApiClient;
use App\Service\Outbound\Fetch\IpValidator;
use App\Service\Outbound\Fetch\UrlGuard;
use App\Tests\Support\FetchWiring;
use App\Tests\Support\StaticDnsResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

final class ActivityPubLinkSourceTest extends TestCase
{
    private const string OBJECT_URL = 'https://lemmy.test/post/1';
    private const string PAGE_OBJECT = '{"type":"Page","attachment":[{"type":"Link","href":"https://github.com/a/b"}]}';

    public function testAsksForTheObjectAsActivityPub(): void
    {
        /** @var list<array{string, string, array<string, mixed>}> $requests */
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$method, $url, $options];

            return new MockResponse(self::PAGE_OBJECT, [
                'response_headers' => ['Content-Type' => 'application/activity+json'],
            ]);
        });

        $linked = (new ActivityPubLinkSource($this->client($http)))->findLinkedUrl(self::OBJECT_URL);

        self::assertSame('https://github.com/a/b', $linked);
        self::assertCount(1, $requests);
        [$method, $url, $options] = $requests[0];
        self::assertSame('GET', $method);
        self::assertSame(self::OBJECT_URL, $url);
        /** @var list<string> $headers */
        $headers = $options['headers'];
        self::assertContains(
            'Accept: application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"',
            $headers,
        );
        self::assertSame(3.0, $options['timeout']);
        self::assertSame(3.0, $options['max_duration']);
    }

    #[DataProvider('unusableAnswers')]
    public function testAnUnusableAnswerIsNull(MockResponse $answer): void
    {
        $source = new ActivityPubLinkSource($this->client(new MockHttpClient($answer)));

        self::assertNull($source->findLinkedUrl(self::OBJECT_URL));
    }

    /** @return iterable<string, array{MockResponse}> */
    public static function unusableAnswers(): iterable
    {
        yield 'not found' => [new MockResponse('', ['http_code' => Response::HTTP_NOT_FOUND])];
        yield 'server error' => [new MockResponse('', ['http_code' => Response::HTTP_INTERNAL_SERVER_ERROR])];
        yield 'html page' => [new MockResponse('<html><body>Hi</body></html>')];
        yield 'empty list' => [new MockResponse('[]')];
        yield 'object without link' => [new MockResponse('{"type":"Note"}')];
        yield 'transport error' => [new MockResponse('', ['error' => 'Connection reset'])];
    }

    public function testABlockedHostIsNull(): void
    {
        $source = new ActivityPubLinkSource($this->client(new MockHttpClient()));

        self::assertNull($source->findLinkedUrl('http://127.0.0.1/post/1'));
    }

    private function client(MockHttpClient $http): GuardedApiClient
    {
        $guard = new UrlGuard(new StaticDnsResolver(['lemmy.test' => ['93.184.216.34']]), new IpValidator());

        return FetchWiring::guardedApiClient($http, $guard);
    }
}
