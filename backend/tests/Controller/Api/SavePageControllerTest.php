<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\ArticleSummary;
use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\SavedEntryOrigin;
use App\Entity\Subscription;
use App\Entity\SummaryTarget;
use App\Entity\User;
use App\Entity\UserChange;
use App\Enum\FeedLanguage;
use App\Enum\UserChangeKind;
use App\Repository\OpenedPageRepository;
use App\Service\Content\Reader\Model\ExtractionFailure;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\Model\PagePreviewModel;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Library\SavedPosts\SavedFeeds;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeArticleExtractor;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\ReaderEndpointFixtures;
use App\Tests\Support\SignsReaderUrls;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;

final class SavePageControllerTest extends ApiTestCase
{
    use NamesLabels;
    use ReaderEndpointFixtures;
    use SignsReaderUrls;

    private const string URL = 'https://example.com/u/private-token?utm_source=mail#part';

    private KernelBrowser $client;
    private FakeArticleExtractor $extractor;
    private ?string $openedArticleDirectory = null;

    protected function setUp(): void
    {
        $this->clearReaderRateLimiter();
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->extractor = $this->installFake();
        $this->extractor->willReturn(self::buildPage());
    }

    protected function tearDown(): void
    {
        if ($this->openedArticleDirectory !== null) {
            new Filesystem()->remove($this->openedArticleDirectory);
        }
        parent::tearDown();
    }

    public function testKeepingAPageJustOpenedReadsItOnce(): void
    {
        $this->rememberOpenedArticlesBetweenRequests();
        $publishedAt = new \DateTimeImmutable('2025-09-23 08:30:09', new \DateTimeZone('UTC'));
        $this->extractor->willReturn(self::buildPage()->withPublishedAt($publishedAt));
        $reader = $this->factory()->create('save-opened@example.com');

        $this->requestOpen($reader);
        $entryId = $this->savePage($reader, 'kept');

        self::assertCount(1, $this->extractor->calls);
        $entry = $this->requireEntry($entryId);
        self::assertSame('<p>The whole text</p>', $entry->getText()->getContentHtml());
        self::assertSame('2025-09-23 08:30:09', $entry->getPublishedAt()?->format('Y-m-d H:i:s'));
    }

    public function testReloadingAPageReadsItAgain(): void
    {
        $this->rememberOpenedArticlesBetweenRequests();
        $reader = $this->factory()->create('reload-opened@example.com');

        $this->requestOpen($reader);
        $this->requestOpen($reader);

        self::assertCount(2, $this->extractor->calls);
    }

    public function testAKeptPageIsStoredWithItsTextAndListedUnderKept(): void
    {
        $reader = $this->factory()->create('save-page@example.com');

        $entryId = $this->savePage($reader, 'kept');

        $entry = $this->requireEntry($entryId);
        self::assertSame(self::URL, $entry->getUrl());
        self::assertSame('page:' . self::URL, $entry->getGuid());
        self::assertSame('A page', $entry->getTitle());
        self::assertSame('Jana Steger', $entry->getAuthor()->getName());
        self::assertSame('<p>The whole text</p>', $entry->getText()->getContentHtml());
        self::assertSame('What it is about', $entry->getText()->getSummary());
        self::assertSame(FeedLanguage::English, $entry->getText()->getLanguage());
        self::assertSame('https://example.com/lead.jpg', $entry->getImageUrl());
        $origin = $this->entityManager()->find(SavedEntryOrigin::class, $entryId)?->origin();
        self::assertSame('Example', $origin?->title);
        self::assertSame('https://example.com/icon.png', $origin->faviconUrl);
        self::assertSame([$entryId], $this->listedIds($reader, 'kept'));
        self::assertSame([], $this->listedIds($reader, 'favorites'));
        self::assertTrue($this->requireState($entryId)->isViewed());
    }

    public function testAPageWithoutTitleAndPreviewIsNamedByItsSite(): void
    {
        $reader = $this->factory()->create('save-bare@example.com');
        $this->extractor->willReturn(self::buildBarePage('Bare site'));

        $entryId = $this->savePage($reader, 'kept');

        $entry = $this->requireEntry($entryId);
        self::assertSame('Bare site', $entry->getTitle());
        self::assertSame(str_repeat('ü', 255), $entry->getAuthor()->getName());
        self::assertNull($entry->getImageUrl());
        self::assertNull($entry->getText()->getLanguage());
        $origin = $this->entityManager()->find(SavedEntryOrigin::class, $entryId)?->origin();
        self::assertSame('Bare site', $origin?->title);
    }

    public function testAKeptVideoKeepsItsDateAndIsListedAsNew(): void
    {
        $reader = $this->factory()->create('save-video@example.com');
        $publishedAt = new \DateTimeImmutable('2025-09-23 08:30:09', new \DateTimeZone('UTC'));
        $this->extractor->willReturn(self::buildPage()->withPublishedAt($publishedAt));

        $entry = $this->requireEntry($this->savePage($reader, 'kept'));

        self::assertSame('2025-09-23 08:30:09', $entry->getPublishedAt()?->format('Y-m-d H:i:s'));
        self::assertGreaterThan($publishedAt, $entry->getEffectiveDate());
    }

    public function testAPageWithoutAnyNameIsNamedByItsAddress(): void
    {
        $reader = $this->factory()->create('save-nameless@example.com');
        $this->extractor->willReturn(self::buildBarePage(null));

        self::assertSame(self::URL, $this->requireEntry($this->savePage($reader, 'kept'))->getTitle());
    }

    public function testASavedPageTellsTheReadersOtherTabs(): void
    {
        $reader = $this->factory()->create('save-tabs@example.com');

        $this->savePage($reader, 'kept');

        $changes = $this->entityManager()->getRepository(UserChange::class);
        self::assertGreaterThan(0, $changes->count(['kind' => UserChangeKind::ReaderWide]));
    }

    public function testAFavouritePageIsOnlyAFavourite(): void
    {
        $reader = $this->factory()->create('save-favourite@example.com');

        $entryId = $this->savePage($reader, 'favorite');

        self::assertSame([$entryId], $this->listedIds($reader, 'favorites'));
        self::assertSame([], $this->listedIds($reader, 'kept'));
        self::assertTrue($this->requireState($entryId)->isViewed());
    }

    public function testTheSecondMarkGoesToTheSameArticle(): void
    {
        $reader = $this->factory()->create('save-twice@example.com');

        $kept = $this->savePage($reader, 'kept');
        $favourite = $this->savePage($reader, 'favorite');

        self::assertSame($kept, $favourite);
        self::assertSame([$kept], $this->listedIds($reader, 'kept'));
        self::assertSame([$kept], $this->listedIds($reader, 'favorites'));
        self::assertCount(1, $this->extractor->calls);
    }

    public function testAnArticleOfTheReadersFeedIsMarkedInsteadOfCopied(): void
    {
        $reader = $this->factory()->create('save-own-feed@example.com');
        $entry = $this->subscribedEntry($reader);

        self::assertSame($entry->requireId(), $this->savePage($reader, 'kept'));
        self::assertSame([$entry->requireId()], $this->listedIds($reader, 'kept'));
        self::assertSame(1, $this->entityManager()->getRepository(Entry::class)->count([]));
        self::assertSame(1, $this->entityManager()->getRepository(Feed::class)->count([]));
    }

    public function testARescuedArticleNamedByTheAddressDoesNotBlockSaving(): void
    {
        $reader = $this->factory()->create('save-guid-clash@example.com');
        $savedFeeds = self::getContainer()->get(SavedFeeds::class);
        self::assertInstanceOf(SavedFeeds::class, $savedFeeds);
        $feed = $savedFeeds->ensureSubscription($reader, null)->getFeed();
        $now = new \DateTimeImmutable('2026-12-01 10:00:00');
        $rescued = new Entry($feed, self::URL, 'https://example.com/pretty', 'Rescued', $now, $now);
        $this->entityManager()->persist($rescued);
        $this->entityManager()->flush();

        self::assertSame([$this->savePage($reader, 'kept')], $this->listedIds($reader, 'kept'));
    }

    public function testAnotherReadersLinkIsNotFoundAndStoresNothing(): void
    {
        $owner = $this->factory()->create('save-owner@example.com');
        $stranger = $this->factory()->create('save-stranger@example.com');

        $this->requestSave($stranger, $this->userTokenFor($owner, self::URL), 'kept');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(0, $this->entityManager()->getRepository(Entry::class)->count([]));
        self::assertSame([], $this->extractor->calls);
    }

    public function testASavedPageIsNotFoundForAnotherReader(): void
    {
        $entryId = $this->savePage($this->factory()->create('saved-owner@example.com'), 'kept');
        $stranger = $this->factory()->create('saved-stranger@example.com');

        $this->client->request('GET', '/api/entries/' . $entryId, server: $this->bearerFor($stranger));

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testTwoReadersSavingOnePageHoldAnArticleEach(): void
    {
        $first = $this->savePage($this->factory()->create('save-first@example.com'), 'kept');
        $second = $this->savePage($this->factory()->create('save-second@example.com'), 'kept');

        self::assertNotSame($first, $second);
    }

    public function testASavedPageReachesNoSharedRow(): void
    {
        $this->savePage($this->factory()->create('save-unshared@example.com'), 'kept');

        $connection = $this->entityManager()->getConnection();
        self::assertSame([], $connection->fetchFirstColumn('SELECT url FROM shared_link'));
    }

    public function testAPageThatCannotBeReadIsNotSaved(): void
    {
        $reader = $this->factory()->create('save-unreadable@example.com');
        $this->extractor->willReturn(ExtractionResultModel::failed(self::URL, ExtractionFailure::Fetch));

        $this->requestSave($reader, $this->userTokenFor($reader, self::URL), 'kept');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('page_not_readable', $this->payload($this->client)['type']);
        self::assertSame(0, $this->entityManager()->getRepository(Entry::class)->count([]));
    }

    public function testAnUnknownMarkIsRejected(): void
    {
        $reader = $this->factory()->create('save-unknown-mark@example.com');

        $this->requestSave($reader, $this->userTokenFor($reader, self::URL), 'shared');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testTheLinksSummaryMovesToTheArticle(): void
    {
        $reader = $this->factory()->create('save-summary@example.com');
        $this->postToReader($this->client, $this->bearerFor($reader), [
            'url' => self::URL,
            'token' => $this->userTokenFor($reader, self::URL),
        ]);
        $this->summarisePage($reader);

        $entryId = $this->savePage($reader, 'kept');

        $this->client->request('GET', '/api/entries/' . $entryId, server: $this->bearerFor($reader));
        $summary = $this->payload($this->client)['aiSummary'];
        self::assertIsArray($summary);
        self::assertSame('In short.', $summary['text']);
    }

    public function testRemovingTheLastMarkDeletesTheArticle(): void
    {
        $reader = $this->factory()->create('save-remove@example.com');
        $entryId = $this->savePage($reader, 'kept');

        $this->removeKeep($reader, $entryId);

        self::assertSame(0, $this->entityManager()->getRepository(Entry::class)->count([]));
    }

    public function testRemovingTheLastMarkOfALabelledPageLeavesItToTheCleanUp(): void
    {
        $reader = $this->factory()->create('save-labelled@example.com');
        $labelId = $this->labelNamed($reader, 'Work')->requireId();
        $entryId = $this->savePage($reader, 'kept');
        $labelPath = '/api/entries/' . $entryId . '/labels/' . $labelId;
        $this->client->request('PUT', $labelPath, server: $this->bearerFor($reader));
        self::assertResponseIsSuccessful();

        $this->removeKeep($reader, $entryId);
        self::assertFalse($this->requireState($entryId)->isKept());

        $this->client->request('DELETE', $labelPath, server: $this->bearerFor($reader));
        self::assertResponseIsSuccessful();
        self::assertSame($entryId, $this->requireEntry($entryId)->requireId());
    }

    public function testSavingSpendsTheReaderBudget(): void
    {
        $reader = $this->factory()->create('save-budget@example.com');
        $this->spendReaderBudget($reader);

        $this->requestSave($reader, $this->userTokenFor($reader, self::URL), 'kept');

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    private static function buildPage(): ExtractionResultModel
    {
        return ExtractionResultModel::ok(
            url: self::URL,
            title: 'A page',
            byline: 'Jana Steger',
            siteName: 'Example',
            contentHtml: '<p>The whole text</p>',
            excerpt: 'What it is about',
            preview: new PagePreviewModel(
                self::URL,
                'A page',
                'What it is about',
                'https://example.com/lead.jpg',
                'Example',
                FeedLanguage::English,
                'https://example.com/icon.png',
            ),
        );
    }

    private static function buildBarePage(?string $siteName): ExtractionResultModel
    {
        return ExtractionResultModel::ok(
            url: self::URL,
            title: ' ',
            byline: str_repeat('ü', 300),
            siteName: $siteName,
            contentHtml: '<p>The whole text</p>',
            excerpt: null,
        );
    }

    private function savePage(User $reader, string $mark): int
    {
        $this->requestSave($reader, $this->userTokenFor($reader, self::URL), $mark);
        self::assertResponseIsSuccessful();
        $entryId = $this->payload($this->client)['entryId'];
        self::assertIsInt($entryId);

        return $entryId;
    }

    private function removeKeep(User $reader, int $entryId): void
    {
        $this->client->request(
            'PATCH',
            '/api/entries/' . $entryId . '/state',
            server: [...$this->bearerFor($reader), 'CONTENT_TYPE' => 'application/json'],
            content: '{"isKept":false}',
        );
        self::assertResponseIsSuccessful();
    }

    private function requestOpen(User $reader): void
    {
        $this->postToReader(
            $this->client,
            $this->bearerFor($reader),
            ['url' => self::URL, 'token' => $this->userTokenFor($reader, self::URL)],
        );
        self::assertResponseIsSuccessful();
    }

    private function rememberOpenedArticlesBetweenRequests(): void
    {
        $this->openedArticleDirectory = sys_get_temp_dir() . '/opened-article-' . bin2hex(random_bytes(6));
        self::getContainer()->set(
            'opened_article.cache',
            new TraceableAdapter(new FilesystemAdapter('opened', 3600, $this->openedArticleDirectory)),
        );
    }

    private function requestSave(User $reader, string $token, string $mark): void
    {
        $this->postJsonBody(
            $this->client,
            '/api/reader/save',
            ['url' => self::URL, 'token' => $token, 'mark' => $mark],
            $this->bearerFor($reader),
        );
    }

    /** @return list<int> */
    private function listedIds(User $reader, string $view): array
    {
        $this->client->request('GET', '/api/entries?view=' . $view, server: $this->bearerFor($reader));
        self::assertResponseIsSuccessful();
        /** @var list<array{id: int}> $entries */
        $entries = $this->payload($this->client)['entries'];

        return array_column($entries, 'id');
    }

    private function requireEntry(int $entryId): Entry
    {
        $this->entityManager()->clear();

        return $this->entityManager()->find(Entry::class, $entryId) ?? self::fail('The article is not stored.');
    }

    private function requireState(int $entryId): EntryState
    {
        return $this->entityManager()->getRepository(EntryState::class)->findOneBy(['entry' => $entryId])
            ?? self::fail('The article has no state.');
    }

    private function subscribedEntry(User $reader): Entry
    {
        $now = new \DateTimeImmutable('2026-12-01 10:00:00');
        $feed = new Feed('https://example.com/feed.xml');
        $urlHash = new UrlNormalizer()->hash(self::URL);
        $entry = new Entry($feed, 'guid', self::URL, 'From the feed', $now, $now, $urlHash);
        foreach ([$feed, new Subscription($reader, $feed, $now), $entry] as $row) {
            $this->entityManager()->persist($row);
        }
        $this->entityManager()->flush();

        return $entry;
    }

    private function summarisePage(User $reader): void
    {
        $openedPages = self::getContainer()->get(OpenedPageRepository::class);
        self::assertInstanceOf(OpenedPageRepository::class, $openedPages);
        $page = $openedPages->findForUser($reader, self::URL) ?? self::fail('The page was not opened.');
        $this->entityManager()->persist(ArticleSummary::forTarget(
            $page->getUser(),
            SummaryTarget::forOpenedPage($page),
            'In short.',
            null,
            new \DateTimeImmutable('2026-12-01 10:00:00'),
        ));
        $this->entityManager()->flush();
    }
}
