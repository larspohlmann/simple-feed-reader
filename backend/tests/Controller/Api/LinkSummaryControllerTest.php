<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\LinkCardContent;
use App\Entity\User;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\Model\PagePreviewModel;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\ReaderEndpointFixtures;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\ServerSentEvents;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\SignsReaderUrls;
use App\Tests\Support\StubChatClient;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class LinkSummaryControllerTest extends ApiTestCase
{
    use ReaderEndpointFixtures;
    use SignsReaderUrls;

    private const string URL = 'https://example.com/summarised-article';

    private KernelBrowser $client;
    private User $user;

    protected function setUp(): void
    {
        $this->clearReaderRateLimiter();
        $this->client = self::createClient();
        $this->user = $this->factory()->create('link-summary@example.com');
        RecommendationRunFixtures::fromContainer(self::getContainer())->seedReadyAiSettingsFor($this->user, 'qwen3');
    }

    public function testAMismatchedTokenIsRefusedAsTheReaderRefusesIt(): void
    {
        $this->seedLink();

        $this->requestSummary(self::URL, 'not-the-token');

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
        self::assertSame([], $this->chat()->calls());
    }

    public function testASignedUrlWithoutALinkCardIsNotFound(): void
    {
        $url = 'https://example.com/never-shared';

        $this->requestSummary($url, $this->readerTokenFor($url));

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
        self::assertSame('summary_link_not_found', $this->payload($this->client)['type']);
    }

    public function testAPageOpenedWithoutALinkCardCanBeSummarised(): void
    {
        $this->client->disableReboot();
        $url = 'https://example.com/opened-by-hand';
        $this->installFake()->willReturn(ExtractionResultModel::ok(
            url: $url,
            title: 'Extracted',
            byline: null,
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: null,
            preview: new PagePreviewModel($url, 'Opened', null, null, 'Example', null),
        ));
        $this->client->request(
            'GET',
            '/api/reader?' . http_build_query(['url' => $url, 'token' => $this->readerTokenFor($url)]),
            server: $this->bearerFor($this->user),
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->chat()->queueContent('A summary.');

        $this->requestSummary($url, $this->readerTokenFor($url));

        $done = ServerSentEvents::parseLast((string) $this->client->getInternalResponse()->getContent());
        self::assertSame('done', $done['event']);
        self::assertSame('A summary.', $done['data']['text']);
    }

    public function testStreamsTheSummaryAndTheReaderThenCarriesIt(): void
    {
        $this->seedLink();
        $this->chat()->queueContent('A link summary.');

        $this->requestSummary(self::URL, $this->readerTokenFor(self::URL));

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $done = ServerSentEvents::parseLast((string) $this->client->getInternalResponse()->getContent());
        self::assertSame('done', $done['event']);
        self::assertSame('A link summary.', $done['data']['text']);
        self::assertNull($done['data']['source']);

        $this->installFake()->willReturn(ExtractionResultModel::ok(
            url: self::URL,
            title: 'Extracted',
            byline: null,
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: null,
        ));
        $this->client->request(
            'GET',
            '/api/reader?' . http_build_query(['url' => self::URL, 'token' => $this->readerTokenFor(self::URL)]),
            server: $this->bearerFor($this->user),
        );
        $summary = $this->payload($this->client)['aiSummary'];
        self::assertIsArray($summary);
        self::assertSame('A link summary.', $summary['text']);
    }

    private function seedLink(): void
    {
        SharedLinks::of(
            $this->entityManager(),
            new LinkCardContent(self::URL, 'Card title', null, null, 'example.com'),
        );
    }

    private function requestSummary(string $url, string $token): void
    {
        $this->client->request(
            'POST',
            '/api/reader/summary',
            server: $this->jsonBearerFor($this->user),
            content: json_encode(
                ['url' => $url, 'token' => $token, 'text' => implode(' ', array_fill(0, 200, 'word'))],
                \JSON_THROW_ON_ERROR,
            ),
        );
    }

    private function chat(): StubChatClient
    {
        $chat = self::getContainer()->get(StubChatClient::class);
        self::assertInstanceOf(StubChatClient::class, $chat);

        return $chat;
    }
}
