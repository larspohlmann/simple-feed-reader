<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\LinkCardContent;
use App\Entity\User;
use App\Enum\ListCacheStore;
use App\Service\Content\Reader\Model\ExtractionFailure;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\Model\PagePreviewModel;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeArticleExtractor;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\ReaderEndpointFixtures;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\SignsReaderUrls;
use App\Tests\Support\StubChatClient;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/** An opened address can carry a private token in its path, query or fragment, so nothing of it may be shared. */
final class OpenedPagePrivacyTest extends ApiTestCase
{
    use ReaderEndpointFixtures;
    use SignsReaderUrls;
    use SwitchesListCache;

    private const string CARD_URL = 'https://example.com/story';
    private const string PRIVATE_URL = 'https://example.com/u/path-token?key=query-token#fragment-token';

    private KernelBrowser $client;
    private FakeArticleExtractor $extractor;

    protected function setUp(): void
    {
        $this->clearReaderRateLimiter();
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->extractor = $this->installFake();
    }

    public function testAnOpenedPageLeavesNoSharedRow(): void
    {
        $reader = $this->factory()->create('opened-page@example.com');

        $this->openPage($reader, self::PRIVATE_URL, 'A private title');

        self::assertSame([], $this->column('SELECT url FROM shared_link'));
        self::assertSame([self::PRIVATE_URL], $this->column('SELECT url FROM opened_page'));
    }

    public function testACardUnderAnotherSpellingStaysUntouched(): void
    {
        $reader = $this->factory()->create('opened-spelling@example.com');
        $this->storeCard(self::CARD_URL);

        foreach (['#fragment-token', '?utm_source=tracking-token'] as $suffix) {
            $this->openPage($reader, self::CARD_URL . $suffix, 'A private title');
        }

        self::assertSame(
            [['url' => self::CARD_URL, 'title' => 'Card title', 'description' => null, 'site_name' => 'card.example']],
            $this->entityManager()->getConnection()->fetchAllAssociative(
                'SELECT url, title, description, site_name FROM shared_link',
            ),
        );
    }

    public function testACardsSummaryIsNotShownUnderAnotherSpelling(): void
    {
        $reader = $this->readerWithAi('opened-card-summary@example.com');
        $this->storeCard(self::CARD_URL);
        $this->summarise($reader, self::CARD_URL, 'Of the card.');

        $this->openPage($reader, self::CARD_URL . '#elsewhere', 'Title');
        self::assertNull($this->payload($this->client)['aiSummary']);

        $this->openPage($reader, self::CARD_URL, 'Title');
        self::assertSame('Of the card.', $this->shownSummary());
    }

    public function testTwoReadersOfOneAddressKeepARowAndASummaryEach(): void
    {
        $first = $this->readerWithAi('opened-first@example.com');
        $second = $this->readerWithAi('opened-second@example.com');
        $this->openPage($first, self::PRIVATE_URL, 'Title');
        $this->openPage($second, self::PRIVATE_URL, 'Title');
        $this->summarise($first, self::PRIVATE_URL, 'Of the first.');
        $this->summarise($second, self::PRIVATE_URL, 'Of the second.');

        $this->openPage($first, self::PRIVATE_URL, 'Title');
        self::assertSame('Of the first.', $this->shownSummary());
        $this->openPage($second, self::PRIVATE_URL, 'Title');
        self::assertSame('Of the second.', $this->shownSummary());

        $readers = [$first->requireId(), $second->requireId()];
        self::assertEquals($readers, $this->column('SELECT user_id FROM opened_page ORDER BY user_id'));
        self::assertEquals($readers, $this->column(
            'SELECT page.user_id FROM article_summary summary JOIN opened_page page'
            . ' ON page.id = summary.opened_page_id AND page.user_id = summary.user_id ORDER BY page.user_id',
        ));
    }

    public function testAPageOnlyAnotherReaderOpenedCannotBeSummarised(): void
    {
        $this->openPage($this->factory()->create('opened-owner@example.com'), self::PRIVATE_URL, 'Title');
        $stranger = $this->readerWithAi('opened-stranger@example.com');

        $this->requestSummary($stranger, self::PRIVATE_URL, $this->userTokenFor($stranger, self::PRIVATE_URL));

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
    }

    public function testAnotherReadersTokenOpensNothing(): void
    {
        $token = $this->askToOpen($this->factory()->create('token-owner@example.com'), self::PRIVATE_URL);
        $stranger = $this->factory()->create('token-stranger@example.com');
        $this->extractor->willReturn($this->okResult(self::PRIVATE_URL, 'Title'));

        $this->postToReader(
            $this->client,
            $this->bearerFor($stranger),
            ['url' => self::PRIVATE_URL, 'token' => $token],
        );

        $this->assertRefusedAsForged();
        self::assertSame([], $this->extractor->calls);
        self::assertSame([], $this->column('SELECT url FROM opened_page'));
        self::assertSame([], $this->column('SELECT url FROM shared_link'));
    }

    public function testAnotherReadersTokenSummarisesNothing(): void
    {
        $token = $this->askToOpen($this->factory()->create('summary-owner@example.com'), self::PRIVATE_URL);
        $stranger = $this->readerWithAi('summary-stranger@example.com');
        $this->openPage($stranger, self::PRIVATE_URL, 'Title');

        $this->requestSummary($stranger, self::PRIVATE_URL, $token);

        $this->assertRefusedAsForged();
        self::assertSame([], $this->chat()->calls());
        self::assertSame([], $this->column('SELECT id FROM article_summary'));
    }

    /** A form body, unlike JSON, carries bytes that are not UTF-8. */
    #[TestWith(['/api/reader'])]
    #[TestWith(['/api/reader/summary'])]
    public function testAFormBodyCannotPassAUsersTokenOffAsACards(string $path): void
    {
        $owner = $this->factory()->create('form-owner@example.com');
        $token = $this->userTokenFor($owner, self::PRIVATE_URL);
        $stranger = $this->readerWithAi('form-stranger@example.com');
        $this->spendReaderBudget($stranger);
        $joined = $owner->requireId() . "\xFF" . self::PRIVATE_URL;

        $forged = $this->postForm($stranger, $path, $joined, str_repeat('A', 43));
        $attack = $this->postForm($stranger, $path, $joined, $token);

        self::assertSame($forged, $attack);
        self::assertSame(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $attack['status']);
        self::assertSame([], $this->extractor->calls);
        self::assertSame([], $this->chat()->calls());
    }

    #[TestWith(['/api/reader/open'])]
    #[TestWith(['/api/entries/story-related'])]
    #[TestWith(['/api/social/link-composer'])]
    public function testAnAddressIsTakenFromAJsonBodyOnly(string $path): void
    {
        $reader = $this->factory()->create('form-only@example.com');

        $this->postForm($reader, $path, self::PRIVATE_URL, 'no token');

        $this->assertRejected($this->client, Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
    }

    public function testTheOwnTokenOpensAndSummarisesThePage(): void
    {
        $reader = $this->readerWithAi('token-own@example.com');
        $token = $this->askToOpen($reader, self::PRIVATE_URL);
        $this->extractor->willReturn($this->okResult(self::PRIVATE_URL, 'Title'));
        $this->chat()->queueContent('Of the page.');

        $this->postToReader(
            $this->client,
            $this->bearerFor($reader),
            ['url' => self::PRIVATE_URL, 'token' => $token],
        );
        self::assertResponseIsSuccessful();
        $this->requestSummary($reader, self::PRIVATE_URL, $token);

        self::assertResponseIsSuccessful();
        self::assertSame(['Of the page.'], $this->column('SELECT text FROM article_summary'));
    }

    public function testACardsTokenWorksForEveryReader(): void
    {
        $this->storeCard(self::CARD_URL);
        $token = $this->cardTokenFor(self::CARD_URL);
        $this->extractor->willReturn($this->okResult(self::CARD_URL, 'Title'));

        foreach (['card-first@example.com', 'card-second@example.com'] as $email) {
            $reader = $this->readerWithAi($email);
            $this->chat()->queueContent('Of the card.');

            $this->postToReader(
                $this->client,
                $this->bearerFor($reader),
                ['url' => self::CARD_URL, 'token' => $token],
            );
            self::assertResponseIsSuccessful();
            $this->requestSummary($reader, self::CARD_URL, $token);
            self::assertResponseIsSuccessful();
        }

        self::assertCount(2, $this->column('SELECT id FROM article_summary'));
    }

    public function testACardThatAppearsLaterLeavesTheReadersSummaryInPlace(): void
    {
        $reader = $this->readerWithAi('opened-before-card@example.com');
        $this->openPage($reader, self::CARD_URL, 'Title');
        $this->summarise($reader, self::CARD_URL, 'Before the card.');
        $this->storeCard(self::CARD_URL);

        $this->openPage($reader, self::CARD_URL, 'Title');

        self::assertSame('Before the card.', $this->shownSummary());
    }

    public function testOpeningTheCardsExactAddressStoresNoPage(): void
    {
        $reader = $this->factory()->create('opened-exact@example.com');
        $this->storeCard(self::CARD_URL);

        $this->openPage($reader, self::CARD_URL, 'Fresh title');

        self::assertSame(['Fresh title'], $this->column('SELECT title FROM shared_link'));
        self::assertSame([], $this->column('SELECT url FROM opened_page'));
    }

    public function testAFailedOpenStoresNothing(): void
    {
        $reader = $this->factory()->create('opened-failed@example.com');

        $this->read($reader, self::PRIVATE_URL, ExtractionResultModel::failed(
            self::PRIVATE_URL,
            ExtractionFailure::Fetch,
            'HTTP 403',
        ));

        self::assertSame('failed', $this->payload($this->client)['status']);
        self::assertSame([], $this->column('SELECT url FROM opened_page'));
        self::assertSame([], $this->column('SELECT url FROM shared_link'));
    }

    public function testOpeningAPageMarksNoCachedListAsChanged(): void
    {
        $reader = $this->factory()->create('opened-cache@example.com');
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);

        $this->openPage($reader, self::PRIVATE_URL, 'Title');

        self::assertSame([self::PRIVATE_URL], $this->column('SELECT url FROM opened_page'));
        self::assertNull($this->marks()->findUnseenContentToken());
        self::assertSame([], $this->marks()->takeDirtyUsers());
    }

    private function readerWithAi(string $email): User
    {
        $reader = $this->factory()->create($email);
        RecommendationRunFixtures::fromContainer(self::getContainer())->seedReadyAiSettingsFor($reader, 'qwen3');

        return $reader;
    }

    private function storeCard(string $url): void
    {
        SharedLinks::of(
            $this->entityManager(),
            new LinkCardContent($url, 'Card title', null, null, 'card.example'),
        );
    }

    private function openPage(User $reader, string $url, string $title): void
    {
        $this->read($reader, $url, $this->okResult($url, $title));
        self::assertResponseIsSuccessful();
    }

    private function okResult(string $url, string $title): ExtractionResultModel
    {
        return ExtractionResultModel::ok(
            url: $url,
            title: $title,
            byline: null,
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: null,
            preview: new PagePreviewModel($url, $title, 'A private description', null, 'Example', null),
        );
    }

    /** The token the server answers for an address the reader enters. */
    private function askToOpen(User $reader, string $url): string
    {
        $this->client->request(
            'POST',
            '/api/reader/open',
            server: $this->jsonBearerFor($reader),
            content: json_encode(['url' => $url], \JSON_THROW_ON_ERROR),
        );
        $link = $this->payload($this->client)['link'];
        self::assertIsArray($link);
        self::assertIsString($link['readerToken']);

        return $link['readerToken'];
    }

    /** @return array<string, mixed> the problem it answers */
    private function postForm(User $reader, string $path, string $url, string $token): array
    {
        $this->client->request(
            'POST',
            $path,
            ['url' => $url, 'token' => $token, 'text' => 'Any text'],
            server: [...$this->bearerFor($reader), 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
        );

        return $this->payload($this->client);
    }

    private function assertRefusedAsForged(): void
    {
        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
        self::assertSame(
            ['type' => 'not_found', 'title' => 'Not Found', 'status' => Response::HTTP_NOT_FOUND],
            $this->payload($this->client),
        );
    }

    private function read(User $reader, string $url, ExtractionResultModel $result): void
    {
        $this->extractor->willReturn($result);
        $this->postToReader(
            $this->client,
            $this->bearerFor($reader),
            ['url' => $url, 'token' => $this->userTokenFor($reader, $url)],
        );
    }

    private function summarise(User $reader, string $url, string $summary): void
    {
        $this->chat()->queueContent($summary);

        $this->requestSummary($reader, $url, $this->userTokenFor($reader, $url));

        self::assertResponseIsSuccessful();
    }

    private function chat(): StubChatClient
    {
        $chat = self::getContainer()->get(StubChatClient::class);
        self::assertInstanceOf(StubChatClient::class, $chat);

        return $chat;
    }

    private function requestSummary(User $reader, string $url, string $token): void
    {
        $this->client->request(
            'POST',
            '/api/reader/summary',
            server: $this->jsonBearerFor($reader),
            content: json_encode(
                [
                    'url' => $url,
                    'token' => $token,
                    'text' => implode(' ', array_fill(0, 200, 'word')),
                ],
                \JSON_THROW_ON_ERROR,
            ),
        );
    }

    private function shownSummary(): mixed
    {
        $summary = $this->payload($this->client)['aiSummary'];
        self::assertIsArray($summary);

        return $summary['text'];
    }

    /** @return list<mixed> */
    private function column(string $query): array
    {
        return $this->entityManager()->getConnection()->fetchFirstColumn($query);
    }
}
