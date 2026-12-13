<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\ArticleSummary;
use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Entity\SummarySettings;
use App\Entity\SummaryTarget;
use App\Entity\User;
use App\Enum\SummarySource;
use App\Tests\Support\ApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

final class EntryDetailControllerTest extends ApiTestCase
{
    public function testSummaryIsNullWhenNoneIsSaved(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('detail-no-summary@example.com');
        $entry = $this->seedEntry($user);

        $client->request('GET', '/api/entries/' . $entry->requireId(), server: $headers);

        self::assertResponseIsSuccessful();
        $body = $this->payload($client);
        self::assertArrayHasKey('aiSummary', $body);
        self::assertNull($body['aiSummary']);
    }

    public function testASavedSummaryRidesWithTheEntry(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('detail-summary@example.com');
        $entry = $this->seedEntry($user);
        $this->saveSummary($user, $entry);

        $client->request('GET', '/api/entries/' . $entry->requireId(), server: $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(
            [
                'text' => 'Saved text.',
                'source' => 'reader',
                'model' => 'model-x',
                'createdAt' => '2026-12-12T10:00:00+00:00',
            ],
            $this->payload($client)['aiSummary'],
        );
    }

    public function testASavedSummaryIsStillReturnedAfterSummariesAreSwitchedOff(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('detail-summary-off@example.com');
        $entry = $this->seedEntry($user);
        $this->saveSummary($user, $entry);
        $settings = new SummarySettings($user);
        $settings->update(null, false);
        $this->entityManager()->persist($settings);
        $this->entityManager()->flush();

        $client->request('GET', '/api/entries/' . $entry->requireId(), server: $headers);

        self::assertResponseIsSuccessful();
        $summary = $this->payload($client)['aiSummary'];
        self::assertIsArray($summary);
        self::assertSame('Saved text.', $summary['text']);
    }

    public function testAnotherReadersSummaryIsNotShown(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('detail-summary-mine@example.com');
        $other = $this->factory()->create('detail-summary-other@example.com');
        $entry = $this->seedEntry($user);
        $this->saveSummary($other, $entry);

        $client->request('GET', '/api/entries/' . $entry->requireId(), server: $headers);

        self::assertNull($this->payload($client)['aiSummary']);
    }

    public function testOffSiteEntryCarriesItsArticleSite(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('detail-article-site@example.com');
        $entry = $this->seedEntry($user, 'https://offsite-' . uniqid() . '.example/blog/x/');

        $client->request('GET', '/api/entries/' . $entry->requireId(), server: $headers);

        self::assertResponseIsSuccessful();
        $entryPayload = $this->payload($client)['entry'];
        self::assertIsArray($entryPayload);
        $site = $entryPayload['articleSite'];
        self::assertIsArray($site);
        self::assertSame((string) $entry->getUrl(), $site['url']);
        self::assertSame((string) parse_url((string) $entry->getUrl(), \PHP_URL_HOST), $site['name']);
        self::assertNull($site['iconUrl']);
    }

    public function testOwnSiteEntryHasNoArticleSite(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('detail-own-site@example.com');
        $entry = $this->seedEntry($user, 'https://example.com/posts/1');

        $client->request('GET', '/api/entries/' . $entry->requireId(), server: $headers);

        self::assertResponseIsSuccessful();
        $entryPayload = $this->payload($client)['entry'];
        self::assertIsArray($entryPayload);
        self::assertArrayHasKey('articleSite', $entryPayload);
        self::assertNull($entryPayload['articleSite']);
    }

    private function seedEntry(User $user, ?string $url = null): Entry
    {
        $entityManager = $this->entityManager();
        $feed = new Feed('https://example.com/' . uniqid('feed-', true) . '.rss');
        $now = new \DateTimeImmutable('2026-12-12 09:00:00');
        $entry = new Entry($feed, uniqid('guid-', true), $url, 'Title', $now, $now);
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, $now));
        $entityManager->persist($entry);
        $entityManager->flush();

        return $entry;
    }

    private function saveSummary(User $user, Entry $entry): void
    {
        $this->entityManager()->persist(ArticleSummary::forTarget(
            $user,
            SummaryTarget::forEntry($entry, SummarySource::Reader),
            'Saved text.',
            'model-x',
            new \DateTimeImmutable('2026-12-12 10:00:00'),
        ));
        $this->entityManager()->flush();
    }
}
