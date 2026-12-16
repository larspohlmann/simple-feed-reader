<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\User;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\ReaderEndpointFixtures;
use App\Tests\Support\SignsReaderUrls;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class OpenUrlControllerTest extends ApiTestCase
{
    use ReaderEndpointFixtures;
    use SignsReaderUrls;

    private const string URL = 'https://example.com/open-me';

    protected function setUp(): void
    {
        $this->clearReaderRateLimiter();
    }

    public function testAnArticleOfTheReadersFeedIsNamed(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('open-url-own@example.com');
        $entry = $this->subscribedEntry($user, self::URL);

        $this->open($client, $headers, self::URL);

        self::assertResponseIsSuccessful();
        self::assertSame(['entryId' => $entry->requireId(), 'link' => null], $this->payload($client));
    }

    public function testTrackingParametersDoNotHideTheArticle(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('open-url-tracking@example.com');
        $entry = $this->subscribedEntry($user, self::URL);

        $this->open($client, $headers, self::URL . '?utm_source=share');

        self::assertSame($entry->requireId(), $this->payload($client)['entryId']);
    }

    public function testAnotherReadersArticleIsNotNamed(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('open-url-reader@example.com'));
        $this->subscribedEntry($this->factory()->create('open-url-owner@example.com'), self::URL);

        $this->open($client, $headers, self::URL);

        $body = $this->payload($client);
        self::assertNull($body['entryId']);
        self::assertSame(self::URL, $this->linkOf($client)['url']);
    }

    public function testAnUnknownPageIsSignedForTheReader(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('open-url-unknown@example.com'));
        $url = 'https://example.com/page?utm_source=share#part';
        $this->installFake()->willReturn(ExtractionResultModel::ok(
            url: $url,
            title: 'Extracted',
            byline: null,
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: null,
        ));

        $this->open($client, $headers, $url);

        $link = $this->linkOf($client);
        self::assertSame($url, $link['url']);
        self::assertSame($this->readerTokenFor($url), $link['readerToken']);

        $client->request(
            'GET',
            '/api/reader?' . http_build_query(['url' => $link['url'], 'token' => $link['readerToken']]),
            server: $headers,
        );
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    public function testABareHostGetsHttps(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('open-url-bare@example.com'));

        $this->open($client, $headers, ' example.com/a ');

        self::assertSame('https://example.com/a', $this->linkOf($client)['url']);
    }

    #[DataProvider('refusedUrls')]
    public function testARefusedUrlIsUnprocessable(string $url): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('open-url-refused@example.com'));

        $this->open($client, $headers, $url);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertArrayHasKey('url', $this->errorsOf($client));
    }

    /** @return iterable<string, array{string}> */
    public static function refusedUrls(): iterable
    {
        yield 'empty' => [''];
        yield 'ftp' => ['ftp://example.com/a'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'no top level domain' => ['http://localhost/a'];
        yield 'too long' => ['https://example.com/' . str_repeat('a', 2048)];
    }

    public function testASignedOutCallerIsRefused(): void
    {
        $client = self::createClient();

        $this->open($client, [], self::URL);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    private function subscribedEntry(User $user, string $url): Entry
    {
        $entityManager = $this->entityManager();
        $feed = new Feed('https://example.com/' . uniqid('feed', true) . '.xml');
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));
        $hash = self::getContainer()->get(UrlNormalizer::class)->hash($url);
        $entry = new Entry(
            $feed,
            'guid-' . uniqid('', true),
            $url,
            'Title',
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            $hash,
        );
        $entityManager->persist($entry);
        $entityManager->flush();

        return $entry;
    }

    /** @return array{url: string, readerToken: string} */
    private function linkOf(KernelBrowser $client): array
    {
        /** @var array{url: string, readerToken: string} $link */
        $link = $this->payload($client)['link'];

        return $link;
    }

    /** @return array<string, mixed> */
    private function errorsOf(KernelBrowser $client): array
    {
        /** @var array<string, mixed> $errors */
        $errors = $this->payload($client)['errors'];

        return $errors;
    }

    /** @param array<string, string> $headers */
    private function open(KernelBrowser $client, array $headers, string $url): void
    {
        $client->request(
            'POST',
            '/api/reader/open',
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['url' => $url], \JSON_THROW_ON_ERROR),
        );
    }
}
