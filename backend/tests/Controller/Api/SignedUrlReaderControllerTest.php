<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\ArticleSummary;
use App\Entity\LinkCardContent;
use App\Entity\SharedLink;
use App\Entity\SummaryTarget;
use App\Entity\User;
use App\Enum\FeedLanguage;
use App\Service\Content\Reader\Model\ExtractionFailure;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\Model\PagePreviewModel;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\ReaderEndpointFixtures;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\SignsReaderUrls;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

final class SignedUrlReaderControllerTest extends ApiTestCase
{
    use ReaderEndpointFixtures;
    use SignsReaderUrls;

    private const string URL = 'https://example.com/article';

    protected function setUp(): void
    {
        $this->clearReaderRateLimiter();
    }

    public function testExtractsTheSignedCardsPage(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('card-reader-ok@example.com'));
        $fake = $this->installFake();
        $fake->willReturn(ExtractionResultModel::ok(
            url: self::URL,
            title: 'Extracted',
            byline: null,
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: null,
        ));

        $client->request('GET', self::readerPath(self::URL, $this->readerTokenFor(self::URL)), server: $headers);

        self::assertResponseIsSuccessful();
        $body = $this->payload($client);
        self::assertSame('ok', $body['status']);
        self::assertSame('<p>Body</p>', $body['contentHtml']);
        self::assertNull($body['originalHero']);
        self::assertSame([self::URL], $fake->calls);
    }

    public function testTheResponseShapeIsUnchanged(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('card-reader-shape@example.com'));
        $this->installFake()->willReturn(ExtractionResultModel::ok(
            url: self::URL,
            title: 'Extracted',
            byline: null,
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: null,
            preview: new PagePreviewModel(self::URL, 'Declared', null, null, 'Example', FeedLanguage::French),
        ));

        $client->request('GET', self::readerPath(self::URL, $this->readerTokenFor(self::URL)), server: $headers);

        self::assertSame(
            [
                'status', 'url', 'title', 'byline', 'siteName', 'siteIconUrl', 'contentHtml', 'excerpt', 'paywalled',
                'originalHero', 'extractedAt', 'aiSummary',
            ],
            array_keys($this->payload($client)),
        );
    }

    public function testTheReaderCarriesTheReadersSavedLinkSummaryAndNoOnesElse(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('card-reader-summary@example.com');
        $other = $this->factory()->create('card-reader-summary-other@example.com');
        $link = SharedLinks::of($this->entityManager(), new LinkCardContent(self::URL, 'T', null, null, 'example.com'));
        $this->saveLinkSummary($other, $link, 'Not yours.');
        $this->saveLinkSummary($user, $link, 'Yours.');
        $this->installFake()->willReturn(self::okResult());

        $client->request('GET', self::readerPath(self::URL, $this->readerTokenFor(self::URL)), server: $headers);

        self::assertSame(
            ['text' => 'Yours.', 'source' => null, 'model' => 'model-x', 'createdAt' => '2026-12-12T10:00:00+00:00'],
            $this->payload($client)['aiSummary'],
        );
    }

    public function testAnotherReadersLinkSummaryIsNotShown(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('card-reader-nosummary@example.com'));
        $other = $this->factory()->create('card-reader-nosummary-other@example.com');
        $link = SharedLinks::of($this->entityManager(), new LinkCardContent(self::URL, 'T', null, null, 'example.com'));
        $this->saveLinkSummary($other, $link, 'Not yours.');
        $this->installFake()->willReturn(self::okResult());

        $client->request('GET', self::readerPath(self::URL, $this->readerTokenFor(self::URL)), server: $headers);

        self::assertNull($this->payload($client)['aiSummary']);
    }

    private static function okResult(): ExtractionResultModel
    {
        return ExtractionResultModel::ok(
            url: self::URL,
            title: 'Extracted',
            byline: null,
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: null,
        );
    }

    private function saveLinkSummary(User $user, SharedLink $link, string $text): void
    {
        $this->entityManager()->persist(ArticleSummary::forTarget(
            $user,
            SummaryTarget::forLink($link),
            $text,
            'model-x',
            new \DateTimeImmutable('2026-12-12 10:00:00'),
        ));
        $this->entityManager()->flush();
    }

    public function testAnOkReadRefreshesTheSharedLinkOfItsUrl(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('card-reader-refresh@example.com'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $link = SharedLinks::of($entityManager, new LinkCardContent(self::URL, 'First', null, null, 'example.com'));
        $this->installFake()->willReturn(ExtractionResultModel::ok(
            url: self::URL,
            title: 'Extracted',
            byline: null,
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: null,
            preview: new PagePreviewModel(self::URL, 'Declared', null, null, 'Example', FeedLanguage::French),
        ));

        $client->request('GET', self::readerPath(self::URL, $this->readerTokenFor(self::URL)), server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['title' => 'Declared', 'language' => 'fr'],
            $entityManager->getConnection()->fetchAssociative(
                'SELECT title, language FROM shared_link WHERE id = ?',
                [$link->requireId()],
            ),
        );
    }

    public function testAFailedExtractionIsAnsweredWithoutALead(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('card-reader-fail@example.com'));
        $this->installFake()->willReturn(
            ExtractionResultModel::failed(self::URL, ExtractionFailure::Fetch, 'HTTP 403 Forbidden'),
        );

        $client->request('GET', self::readerPath(self::URL, $this->readerTokenFor(self::URL)), server: $headers);

        $body = $this->payload($client);
        self::assertSame('failed', $body['status']);
        self::assertNull($body['originalHero']);
    }

    public function testAForgedTokenIsNotFoundAndSpendsNoBudget(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('card-reader-forged@example.com');
        $headers = $this->bearerFor($user);
        $fake = $this->installFake();
        $this->spendReaderBudget($user);

        $client->request('GET', self::readerPath(self::URL, str_repeat('A', 43)), server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertResponseHeaderSame('content-type', 'application/problem+json');
        self::assertSame([], $fake->calls);
    }

    public function testAnotherCardsTokenIsNotFound(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('card-reader-swapped@example.com'));
        $fake = $this->installFake();

        $client->request(
            'GET',
            self::readerPath('https://elsewhere.example/page', $this->readerTokenFor(self::URL)),
            server: $headers,
        );

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame([], $fake->calls);
    }

    public function testAMissingTokenIsNotFound(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('card-reader-tokenless@example.com'));
        $fake = $this->installFake();

        $client->request('GET', '/api/reader?' . http_build_query(['url' => self::URL]), server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame([], $fake->calls);
    }

    public function testSharesTheEntryReadersBudget(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('card-reader-limit@example.com');
        $headers = $this->bearerFor($user);
        $fake = $this->installFake();
        $this->spendReaderBudget($user);

        $client->request('GET', self::readerPath(self::URL, $this->readerTokenFor(self::URL)), server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertSame([], $fake->calls);
    }

    public function testOfflineReadUsesTheOfflineBudget(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('card-reader-offline@example.com');
        $headers = $this->bearerFor($user);
        $this->installFake()->willReturn(ExtractionResultModel::ok(
            url: self::URL,
            title: 'Extracted',
            byline: null,
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: null,
        ));
        $this->spendReaderBudget($user);

        $client->request('GET', $this->signedPath('offline'), server: $headers);

        self::assertResponseIsSuccessful();
    }

    public function testOfflineReadIsLimitedByItsOwnBudget(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('card-reader-offline-limit@example.com');
        $headers = $this->bearerFor($user);
        $fake = $this->installFake();
        $this->spendOfflineReaderBudget($user);

        $client->request('GET', $this->signedPath('offline'), server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertSame([], $fake->calls);
    }

    public function testPlainReadStillUsesTheReaderBudget(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('card-reader-plain-budget@example.com');
        $headers = $this->bearerFor($user);
        $this->installFake();
        $this->spendOfflineReaderBudget($user);
        $this->spendReaderBudget($user);

        $client->request('GET', self::readerPath(self::URL, $this->readerTokenFor(self::URL)), server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    public function testUnknownForIsABadRequest(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('card-reader-purpose@example.com'));
        $fake = $this->installFake();

        $client->request('GET', $this->signedPath('other'), server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame([], $fake->calls);
    }

    public function testRequiresSigningIn(): void
    {
        $client = self::createClient();

        $client->request('GET', self::readerPath(self::URL, str_repeat('A', 43)));

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    private function signedPath(string $for): string
    {
        return self::readerPath(self::URL, $this->readerTokenFor(self::URL), $for);
    }

    private static function readerPath(string $url, string $token, ?string $for = null): string
    {
        return '/api/reader?' . http_build_query(array_filter(
            ['url' => $url, 'token' => $token, 'for' => $for],
            static fn (?string $value): bool => $value !== null,
        ));
    }
}
