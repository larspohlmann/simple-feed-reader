<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\EntryMedium;
use App\Entity\Feed;
use App\Entity\Headline;
use App\Entity\Subscription;
use App\Entity\User;
use App\Service\Content\Reader\Model\ExtractionFailure;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\Model\PagePreviewModel;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FakeArticleExtractor;
use App\Tests\Support\ReaderEndpointFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

final class EntryReaderControllerTest extends ApiTestCase
{
    use ReaderEndpointFixtures;

    protected function setUp(): void
    {
        $this->clearReaderRateLimiter();
    }

    private function seedEntry(User $user, ?string $url): Entry
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $feed = new Feed('https://example.com/feed-' . uniqid('', true) . '.xml');
        $feed->setTitle('Seeded');
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));

        $entry = new Entry(
            $feed,
            'g-' . uniqid('', true),
            $url,
            'Post',
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
        );
        $entry->recordText($entry->getText()->withContentHtml('<p>The feed body.</p>'));
        $entry->getImage()->storePending('https://example.com/feed.jpg', 800, 450);
        $entityManager->persist($entry);
        $entityManager->flush();

        return $entry;
    }

    private function installOkFake(): FakeArticleExtractor
    {
        $fake = $this->installFake();
        $fake->willReturn(ExtractionResultModel::ok(
            url: 'https://example.com/article',
            title: 'The Title',
            byline: 'A. Writer',
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: 'An excerpt.',
        ));

        return $fake;
    }

    public function testOwnedEntryOkReturnsExtractedArticle(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-ok@example.com');
        $fake = $this->installOkFake();
        $entry = $this->seedEntry($user, 'https://example.com/article');

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('ok', $body['status']);
        self::assertSame('The Title', $body['title']);
        self::assertSame('<p>Body</p>', $body['contentHtml']);
        self::assertSame('A. Writer', $body['byline']);
        self::assertSame('Example', $body['siteName']);
        self::assertSame('An excerpt.', $body['excerpt']);
        self::assertFalse($body['paywalled']);
        // The reader body carries its own lead picture inside contentHtml, so the response declares no reader hero.
        self::assertArrayNotHasKey('readerHero', $body);
        // The feed body carries no picture of its own, so the feed's own image
        // leads the original view.
        self::assertSame(
            ['url' => 'https://example.com/feed.jpg', 'width' => 800, 'height' => 450],
            $body['originalHero'],
        );
        self::assertSame('https://example.com/article', $body['url']);
        self::assertArrayHasKey('extractedAt', $body);
        self::assertSame(['https://example.com/article'], $fake->calls);
    }

    public function testOkResponseCarriesTheSiteIcon(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-icon@example.com');
        $this->installFake()->willReturn(ExtractionResultModel::ok(
            url: 'https://example.com/article',
            title: 'The Title',
            byline: null,
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: null,
            preview: new PagePreviewModel(
                'https://example.com/article',
                'The Title',
                null,
                null,
                'Example',
                null,
                'https://example.com/fav.png',
            ),
        ));
        $entry = $this->seedEntry($user, 'https://example.com/article');

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('https://example.com/fav.png', $body['siteIconUrl']);
    }

    public function testResponseWithoutAnIconCarriesNull(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-no-icon@example.com');
        $this->installOkFake();
        $entry = $this->seedEntry($user, 'https://example.com/article');

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertArrayHasKey('siteIconUrl', $body);
        self::assertNull($body['siteIconUrl']);
    }

    public function testDeclaresAPaywalledPreviewSoTheClientCanSaySo(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-paywalled@example.com');
        $fake = $this->installFake();
        $fake->willReturn(ExtractionResultModel::ok(
            url: 'https://example.com/article',
            title: 'The Title',
            byline: null,
            siteName: null,
            contentHtml: '<p>The free preview.</p>',
            excerpt: null,
            paywalled: true,
        ));
        $entry = $this->seedEntry($user, 'https://example.com/article');

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('ok', $body['status']);
        self::assertTrue($body['paywalled']);
    }

    public function testOwnedEntryFetchFailureReturnsFailedStatus(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-fail@example.com');
        $fake = $this->installFake();
        $fake->willReturn(
            ExtractionResultModel::failed(
                'https://example.com/article',
                ExtractionFailure::Fetch,
                'HTTP 403 Forbidden',
            ),
        );
        $entry = $this->seedEntry($user, 'https://example.com/article');

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('failed', $body['status']);
        self::assertSame('fetch', $body['reason']);
        self::assertSame('HTTP 403 Forbidden', $body['detail']);
        self::assertSame(['https://example.com/article'], $fake->calls);
        // A failed extraction is exactly when the feed's own picture is the only
        // one there is, so the original hero must still be resolved.
        self::assertArrayNotHasKey('readerHero', $body);
        self::assertSame(
            ['url' => 'https://example.com/feed.jpg', 'width' => 800, 'height' => 450],
            $body['originalHero'],
        );
    }

    public function testCarriesTheEntryAuthorIntoTheReaderExtraction(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-author@example.com');
        $fake = $this->installFake();
        $fake->willReturn(ExtractionResultModel::ok(
            'https://example.com/article',
            'The Title',
            null,
            null,
            '<p>Body</p>',
            null,
        ));
        $entry = $this->seedEntry($user, 'https://example.com/article');
        $entry->setAuthor(new EntryAuthor('Jana Steger'));
        $this->flush();

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame('Jana Steger', $fake->hints[0]->author);
    }

    public function testCarriesTheFeedPosterFallbackIntoTheReaderExtraction(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-poster@example.com');
        $fake = $this->installFake();
        $fake->willReturn(ExtractionResultModel::ok(
            'https://example.com/article',
            'The Title',
            null,
            null,
            '<p>Body</p>',
            null,
        ));
        $entry = $this->seedEntry($user, 'https://example.com/article');
        $entry->setMedia(
            [new EntryMedium('https://example.com/clip.mp4', 'video', null, null, 'https://example.com/poster.jpg')],
            [],
        );
        $this->flush();

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame('https://example.com/poster.jpg', $fake->hints[0]->feedMedia->posterFallback());
    }

    public function testOffTopicExtractionOfAFullFeedArticleFallsBackToTheFeed(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-mismatch@example.com');
        $fake = $this->installFake();
        // Readability grabbed page furniture, not the story (#654).
        $fake->willReturn(ExtractionResultModel::ok(
            url: 'https://example.com/article',
            title: 'The Title',
            byline: null,
            siteName: null,
            contentHtml: '<p>+++ dein shop gegen meerweh +++ neu im shop eingetroffen +++</p>',
            excerpt: null,
        ));
        $entry = $this->seedEntry($user, 'https://example.com/article');
        $this->setFeedBody($entry, '<div>' . $this->fullFeedArticle() . '</div>');

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('failed', $body['status']);
        self::assertSame('mismatch', $body['reason']);
        self::assertArrayNotHasKey('readerHero', $body);
    }

    public function testExtractionThatReflectsTheFullFeedArticleStaysOk(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-reflects@example.com');
        $fake = $this->installFake();
        $fake->willReturn(ExtractionResultModel::ok(
            url: 'https://example.com/article',
            title: 'The Title',
            byline: null,
            siteName: null,
            // A clean extraction of the same page shares the feed's wording.
            contentHtml: '<article>' . $this->fullFeedArticle() . '</article>',
            excerpt: null,
        ));
        $entry = $this->seedEntry($user, 'https://example.com/article');
        $this->setFeedBody($entry, '<div>' . $this->fullFeedArticle() . '</div>');

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('ok', $body['status']);
    }

    private function setFeedBody(Entry $entry, string $html): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entry->recordText($entry->getText()->withContentHtml($html));
        $entityManager->flush();
    }

    private function flush(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->flush();
    }

    /** A distinct-worded feed body past the gate's substantial-feed bar. */
    private function fullFeedArticle(): string
    {
        return '<p>Gegen zwanzig Uhr fünfzig empfing die Rettungsleitstelle einen kaum '
            . 'verständlichen Notruf von einer polnischen Segelyacht nördlich von Sassnitz. '
            . 'Sechs Menschen, darunter drei Kinder, standen bereits bis zu den Schienbeinen '
            . 'im Wasser der Ostsee, während viel Seewasser in das zwölf Meter lange Boot '
            . 'eindrang und es langsam zu sinken drohte. Der Seenotrettungskreuzer erreichte '
            . 'den Havaristen nach wenigen Minuten, brachte eine leistungsstarke Lenzpumpe an '
            . 'Bord und stabilisierte die Lage. Anschließend nahm das Tochterboot die Yacht in '
            . 'Schlepp und brachte sie sicher in den Stadthafen von Sassnitz, wo die Feuerwehren '
            . 'die weiteren Sicherungsarbeiten übernahmen. Alle sechs Menschen an Bord blieben '
            . 'unverletzt, die Ursache des Wassereinbruchs blieb zunächst ungeklärt. Die '
            . 'Steilküste des Nationalparks Jasmund erschwerte die Verständigung über Seefunk '
            . 'erheblich, sodass die Besatzung ihre genaue Position erst nach mehreren Versuchen '
            . 'durchgeben konnte. Zum Zeitpunkt des Seenotfalls herrschten schwache Winde aus '
            . 'südwestlicher Richtung und eine vergleichsweise ruhige See.</p>';
    }

    public function testEntryWithoutUrlShortCircuitsWithoutCallingExtractor(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-nourl@example.com');
        $fake = $this->installFake();
        $entry = $this->seedEntry($user, null);

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('failed', $body['status']);
        self::assertSame('no_url', $body['reason']);
        self::assertNull($body['url']);
        self::assertSame([], $fake->calls);
    }

    public function testAPostAnswersFeedBodyIsPostWithoutCallingExtractor(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-post@example.com');
        $fake = $this->installFake();
        $entry = $this->seedEntry($user, 'https://example.social/@a/1');
        $entry->setHeadline(Headline::derived('Post'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->flush();

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('failed', $body['status']);
        self::assertSame('feed_body_is_post', $body['reason']);
        self::assertSame([], $fake->calls);
    }

    public function testAPostIsAnsweredWhenTheReaderBudgetIsSpent(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-post-budget@example.com');
        $this->installFake();
        $post = $this->seedEntry($user, 'https://example.social/@a/2');
        $post->setHeadline(Headline::derived('Post'));
        $article = $this->seedEntry($user, 'https://example.com/article');
        $this->spendReaderBudget($user);

        $client->request('GET', '/api/entries/' . $post->getId() . '/reader', server: $headers);
        self::assertResponseIsSuccessful();
        $client->request('GET', '/api/entries/' . $article->getId() . '/reader', server: $headers);
        self::assertResponseStatusCodeSame(429);
    }

    public function testAUrlLessEntryIsAnsweredWhenTheReaderBudgetIsSpent(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-nourl-budget@example.com');
        $this->installFake();
        $entry = $this->seedEntry($user, null);
        $this->spendReaderBudget($user);

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        self::assertResponseIsSuccessful();
    }

    public function testEntryOfAnotherUserIs404AndDoesNotCallExtractor(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('reader-idor@example.com'));
        $stranger = $this->factory()->create('reader-owner@example.com');
        $fake = $this->installFake();
        $entry = $this->seedEntry($stranger, 'https://example.com/article');

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $fake->calls);
    }

    public function testOwnershipIsCheckedBeforeTheReaderBudget(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-idor-budget@example.com');
        $stranger = $this->factory()->create('reader-owner-budget@example.com');
        $this->installFake();
        $entry = $this->seedEntry($stranger, 'https://example.com/article');
        $this->spendReaderBudget($user);

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheOfflineSyncSpendsItsOwnBudget(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        [$headers, $user] = $this->bearerAndUser('reader-offline-own@example.com');
        $this->installOkFake();
        $entry = $this->seedEntry($user, 'https://example.com/article');
        $this->spendReaderBudget($user);

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', ['for' => 'offline'], server: $headers);
        self::assertResponseIsSuccessful();

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    public function testTheOfflineBudgetLeavesTheReadersOwnAlone(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        [$headers, $user] = $this->bearerAndUser('reader-offline-apart@example.com');
        $this->installOkFake();
        $entry = $this->seedEntry($user, 'https://example.com/article');
        $this->spendOfflineReaderBudget($user);

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', ['for' => 'offline'], server: $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertResponseHasHeader('Retry-After');

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', server: $headers);
        self::assertResponseIsSuccessful();
    }

    public function testAnUnknownPurposeIsABadRequest(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-purpose@example.com');
        $this->installFake();
        $entry = $this->seedEntry($user, 'https://example.com/article');

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', ['for' => 'prefetch'], server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testOwnershipIsCheckedBeforeTheOfflineBudget(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('reader-idor-offline@example.com');
        $stranger = $this->factory()->create('reader-owner-offline@example.com');
        $this->installFake();
        $entry = $this->seedEntry($stranger, 'https://example.com/article');
        $this->spendOfflineReaderBudget($user);

        $client->request('GET', '/api/entries/' . $entry->getId() . '/reader', ['for' => 'offline'], server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAnonymousIsRejected(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/entries/1/reader');
        self::assertResponseStatusCodeSame(401);
    }
}
