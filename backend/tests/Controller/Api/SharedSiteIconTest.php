<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\LinkCardContent;
use App\Entity\Subscription;
use App\Entity\User;
use App\Service\Content\ArticleSite\SiteIcon\SiteIconInterface;
use App\Service\Outbound\Fetch\IpValidator;
use App\Service\Outbound\Fetch\RedirectFollower;
use App\Service\Outbound\Fetch\UrlGuard;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FetchWiring;
use App\Tests\Support\NoEgressProxy;
use App\Tests\Support\ReaderEndpointFixtures;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\SignsReaderUrls;
use App\Tests\Support\StaticDnsResolver;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Runs the real extractor, so a write made inside it is seen: the icon cache is keyed by host, for every user. */
final class SharedSiteIconTest extends ApiTestCase
{
    use NoEgressProxy;
    use ReaderEndpointFixtures;
    use SignsReaderUrls;

    private const string PAGE_URL = 'https://site.test/share/PRIVATE-TOKEN/';
    private const string ICON_URL = 'https://site.test/share/PRIVATE-TOKEN/favicon.ico';
    private const string OTHER_ARTICLE = 'https://site.test/another-article';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->clearReaderRateLimiter();
        $this->client = self::createClient();
        $this->installPage();
    }

    public function testAnOpenedPagesIconReachesItsReaderAlone(): void
    {
        $this->openAddress($this->factory()->create('icon-opened@example.com'), self::PAGE_URL);

        self::assertNull($this->findKnownIcon());
    }

    public function testTheIconOfACardOpenedByAnotherSpellingIsNotShared(): void
    {
        $this->storeCard();

        $this->openAddress($this->factory()->create('icon-spelling@example.com'), self::PAGE_URL . '#part');

        self::assertNull($this->findKnownIcon());
    }

    public function testACardsIconIsRememberedForItsSite(): void
    {
        $this->storeCard();

        $this->openAddress($this->factory()->create('icon-card@example.com'), self::PAGE_URL);

        self::assertSame(self::ICON_URL, $this->findKnownIcon());
    }

    public function testAFeedArticlesIconIsRememberedForItsSite(): void
    {
        [$headers, $user] = $this->bearerAndUser('icon-entry@example.com');
        $entry = $this->storeEntry($user);

        $this->client->request('GET', '/api/entries/' . $entry->requireId() . '/reader', server: $headers);

        $this->assertReadWithItsIcon();
        self::assertSame(self::ICON_URL, $this->findKnownIcon());
    }

    private function openAddress(User $reader, string $url): void
    {
        $this->client->request(
            'GET',
            '/api/reader?' . http_build_query(['url' => $url, 'token' => $this->readerTokenFor($url)]),
            server: $this->bearerFor($reader),
        );
        $this->assertReadWithItsIcon();
    }

    private function assertReadWithItsIcon(): void
    {
        $body = $this->payload($this->client);
        self::assertSame('ok', $body['status']);
        self::assertSame(self::ICON_URL, $body['siteIconUrl']);
    }

    private function findKnownIcon(): ?string
    {
        $siteIcons = self::getContainer()->get(SiteIconInterface::class);
        self::assertInstanceOf(SiteIconInterface::class, $siteIcons);

        return $siteIcons->findKnownIcon(self::OTHER_ARTICLE);
    }

    private function installPage(): void
    {
        $article = file_get_contents(\dirname(__DIR__, 2) . '/Fixtures/reader/article.html');
        self::assertIsString($article);
        $page = str_replace('<title>', '<link rel="icon" href="favicon.ico"><title>', $article);
        self::getContainer()->set(RedirectFollower::class, FetchWiring::redirectFollower(
            new MockHttpClient(static fn (): MockResponse => new MockResponse($page)),
            $this->noEgressProxy(),
            new UrlGuard(new StaticDnsResolver(['site.test' => ['93.184.216.34']]), new IpValidator()),
        ));
    }

    private function storeCard(): void
    {
        SharedLinks::of($this->entityManager(), new LinkCardContent(self::PAGE_URL, 'Card', null, null, 'site.test'));
    }

    private function storeEntry(User $user): Entry
    {
        $now = new \DateTimeImmutable('2026-12-16 10:00:00');
        $feed = new Feed('https://feed.example/icons.xml');
        $entry = new Entry($feed, 'icon-entry', self::PAGE_URL, 'Post', $now, $now);
        $entityManager = $this->entityManager();
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, $now));
        $entityManager->persist($entry);
        $entityManager->flush();

        return $entry;
    }
}
