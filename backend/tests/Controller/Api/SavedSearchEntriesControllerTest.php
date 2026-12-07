<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Category;
use App\Entity\Entry;
use App\Entity\EntryCategory;
use App\Entity\Feed;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchEntry;
use App\Entity\Subscription;
use App\Entity\User;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\ReadsEntryStates;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The combined saved-search list and its mark-read.
 */
final class SavedSearchEntriesControllerTest extends ApiTestCase
{
    use ReadsEntryStates;

    private function seedSubscribedFeed(User $user): Feed
    {
        $entityManager = $this->entityManager();
        $feed = new Feed('https://example.com/feed-' . uniqid('', true) . '.xml');
        $feed->setTitle('Seeded');
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));

        return $feed;
    }

    private function seedEntry(Feed $feed, string $title, \DateTimeImmutable $publishedAt): Entry
    {
        $entry = new Entry(
            $feed,
            'guid-' . uniqid('', true),
            'https://example.com/' . uniqid('', true),
            $title,
            $publishedAt,
            $publishedAt,
        );
        $entry->setPublishedAt($publishedAt);
        $this->entityManager()->persist($entry);

        return $entry;
    }

    private function member(SavedSearch $search, Entry $entry): void
    {
        $this->entityManager()->persist(
            new SavedSearchEntry($search, $entry, new \DateTimeImmutable('2026-09-22T10:00:00')),
        );
        $this->entityManager()->flush();
    }

    /**
     * A climate search with a later and an earlier member, seeded newer-first so
     * the earlier entry's lower id cannot fake an oldest-first order.
     */
    private function seedTwoClimateMembers(User $user): SavedSearch
    {
        $feed = $this->seedSubscribedFeed($user);
        $later = $this->seedEntry($feed, 'Climate later', new \DateTimeImmutable('2026-07-05T00:00:00Z'));
        $earlier = $this->seedEntry($feed, 'Climate earlier', new \DateTimeImmutable('2026-07-02T00:00:00Z'));
        $search = new SavedSearch($user, 'climate', false);
        $this->entityManager()->persist($search);
        $this->entityManager()->flush();
        $this->member($search, $later);
        $this->member($search, $earlier);

        return $search;
    }

    public function testListsMatchesOfEverySavedSearch(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('list-matches@example.com');
        $headers = $this->jsonBearerFor($user);
        $feed = $this->seedSubscribedFeed($user);
        $climate = $this->seedEntry($feed, 'Climate report', new \DateTimeImmutable('2026-07-02T00:00:00Z'));
        $rocket = $this->seedEntry($feed, 'Rocket launch', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->seedEntry($feed, 'Nothing to see', new \DateTimeImmutable('2026-07-03T00:00:00Z'));
        $climateSearch = new SavedSearch($user, 'climate', false);
        $rocketSearch = new SavedSearch($user, 'rocket', false);
        $this->entityManager()->persist($climateSearch);
        $this->entityManager()->persist($rocketSearch);
        $this->entityManager()->flush();
        $this->member($climateSearch, $climate);
        $this->member($rocketSearch, $rocket);

        $client->request(
            'PATCH',
            '/api/entries/' . $climate->getId() . '/state',
            server: $headers,
            content: json_encode(['isHidden' => true], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $client->request('GET', '/api/entries/saved-searches', server: $headers);

        self::assertResponseIsSuccessful();
        $body = $this->payload($client);
        self::assertIsArray($body['entries']);
        $titles = array_column($body['entries'], 'title');
        self::assertSame(['Climate report', 'Rocket launch'], $titles);
    }

    public function testMatchingEntryCarriesAnExcerptButNoContentHtml(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('saved-search-excerpt@example.com');
        $headers = $this->jsonBearerFor($user);
        $feed = $this->seedSubscribedFeed($user);
        $entry = $this->seedEntry($feed, 'Climate report', new \DateTimeImmutable('2026-07-02T00:00:00Z'));
        $entry->recordText($entry->getText()->withContentHtml('<p>Climate body text.</p>'));
        $search = new SavedSearch($user, 'climate', false);
        $this->entityManager()->persist($search);
        $this->entityManager()->flush();
        $this->member($search, $entry);

        $client->request('GET', '/api/entries/saved-searches', server: $headers);

        self::assertResponseIsSuccessful();
        $body = $this->payload($client);
        self::assertIsArray($body['entries']);
        $first = $body['entries'][0];
        self::assertIsArray($first);
        self::assertArrayNotHasKey('contentHtml', $first);
        self::assertSame('Climate body text.', $first['excerpt']);
    }

    public function testMatchingEntryCarriesSavedSearchMembership(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('saved-search-membership@example.com');
        $headers = $this->jsonBearerFor($user);
        $feed = $this->seedSubscribedFeed($user);
        $entry = $this->seedEntry($feed, 'Climate report', new \DateTimeImmutable('2026-07-02T00:00:00Z'));
        $search = new SavedSearch($user, 'climate', false);
        $this->entityManager()->persist($search);
        $this->entityManager()->flush();
        $search->setSlug($search->getId() . '-climate');
        $this->member($search, $entry);

        $client->request('GET', '/api/entries/saved-searches', server: $headers);

        self::assertResponseIsSuccessful();
        $body = $this->payload($client);
        self::assertIsArray($body['entries']);
        $first = $body['entries'][0];
        self::assertIsArray($first);
        self::assertIsInt($first['id']);
        self::assertSame(
            [['id' => $search->getId(), 'slug' => $search->getSlug(), 'term' => $search->getTerm()]],
            $this->fetchEntryStates($client, $headers, [$first['id']])[$first['id']]['savedSearches'],
        );
    }

    public function testMatchingEntryCarriesItsFeedDeclaredCategories(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('saved-search-categories@example.com');
        $headers = $this->jsonBearerFor($user);
        $feed = $this->seedSubscribedFeed($user);
        $entry = $this->seedEntry($feed, 'Climate report', new \DateTimeImmutable('2026-07-02T00:00:00Z'));
        $category = new Category('world', '');
        $this->entityManager()->persist($category);
        $this->entityManager()->persist(new EntryCategory($entry, $category, 0, 'World'));
        $search = new SavedSearch($user, 'climate', false);
        $this->entityManager()->persist($search);
        $this->entityManager()->flush();
        $this->member($search, $entry);

        $client->request('GET', '/api/entries/saved-searches', server: $headers);

        self::assertResponseIsSuccessful();
        $body = $this->payload($client);
        self::assertIsArray($body['entries']);
        $first = $body['entries'][0];
        self::assertIsArray($first);
        self::assertSame(['World'], $first['categories']);
    }

    public function testTheListShowsEverySavedSearchEachEntryBelongsTo(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('matched-search@example.com');
        $headers = $this->jsonBearerFor($user);
        $feed = $this->seedSubscribedFeed($user);
        $climateReport = $this->seedEntry($feed, 'Climate report', new \DateTimeImmutable('2026-07-02T00:00:00Z'));
        $rocketLaunch = $this->seedEntry($feed, 'Rocket launch', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $climateRocket = $this->seedEntry($feed, 'Climate rocket', new \DateTimeImmutable('2026-07-03T00:00:00Z'));
        $climateSearch = new SavedSearch($user, 'climate', false);
        $this->entityManager()->persist($climateSearch);
        $this->entityManager()->flush();
        $rocketSearch = new SavedSearch($user, 'rocket', false);
        $this->entityManager()->persist($rocketSearch);
        $this->entityManager()->flush();
        $this->member($climateSearch, $climateReport);
        $this->member($rocketSearch, $rocketLaunch);
        $this->member($climateSearch, $climateRocket);
        $this->member($rocketSearch, $climateRocket);

        $client->request('GET', '/api/entries/saved-searches', server: $headers);

        self::assertResponseIsSuccessful();
        $body = $this->payload($client);
        self::assertIsArray($body['entries']);
        self::assertSame(
            [$climateSearch->getId()],
            $this->savedSearchIdsOf($client, $headers, $this->entryIdByTitle($body, 'Climate report')),
        );
        self::assertSame(
            [$rocketSearch->getId()],
            $this->savedSearchIdsOf($client, $headers, $this->entryIdByTitle($body, 'Rocket launch')),
        );
        // Matches both searches: they must both be listed, newest-saved first
        // (findForUser's stable id-DESC order — not the sidebar's unread-first
        // re-ranking), proving the pill order follows that order and not insertion.
        self::assertSame(
            [$rocketSearch->getId(), $climateSearch->getId()],
            $this->savedSearchIdsOf($client, $headers, $this->entryIdByTitle($body, 'Climate rocket')),
        );
    }

    /** @param array<string, mixed> $body */
    private function entryIdByTitle(array $body, string $title): int
    {
        self::assertIsArray($body['entries']);
        foreach ($body['entries'] as $entry) {
            self::assertIsArray($entry);
            if ($entry['title'] === $title) {
                self::assertIsInt($entry['id']);

                return $entry['id'];
            }
        }

        self::fail(\sprintf('No entry titled "%s" in the response.', $title));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return list<int>
     */
    private function savedSearchIdsOf(KernelBrowser $client, array $headers, int $entryId): array
    {
        $savedSearches = $this->fetchEntryStates($client, $headers, [$entryId])[$entryId]['savedSearches'];
        self::assertIsArray($savedSearches);

        return array_values(array_map(static function (mixed $savedSearch): int {
            self::assertIsArray($savedSearch);
            self::assertIsInt($savedSearch['id']);

            return $savedSearch['id'];
        }, $savedSearches));
    }

    public function testUnreadFlagNarrowsTheList(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('unread-narrows@example.com');
        $headers = $this->jsonBearerFor($user);
        $feed = $this->seedSubscribedFeed($user);
        $read = $this->seedEntry($feed, 'Climate read', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $unread = $this->seedEntry($feed, 'Climate unread', new \DateTimeImmutable('2026-07-02T00:00:00Z'));
        $search = new SavedSearch($user, 'climate', false);
        $this->entityManager()->persist($search);
        $this->entityManager()->flush();
        $this->member($search, $read);
        $this->member($search, $unread);

        $client->request(
            'PATCH',
            '/api/entries/' . $read->getId() . '/state',
            server: $headers,
            content: json_encode(['isHidden' => true], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $client->request('GET', '/api/entries/saved-searches?unread=1', server: $headers);

        self::assertResponseIsSuccessful();
        $body = $this->payload($client);
        self::assertIsArray($body['entries']);
        self::assertCount(1, $body['entries']);
        $first = $body['entries'][0];
        self::assertIsArray($first);
        self::assertSame('Climate unread', $first['title']);
    }

    public function testWithoutSavedSearchesTheListIsEmpty(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('no-searches@example.com');
        $headers = $this->jsonBearerFor($user);
        $feed = $this->seedSubscribedFeed($user);
        $this->seedEntry($feed, 'Climate report', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager()->flush();

        $client->request('GET', '/api/entries/saved-searches', server: $headers);

        self::assertResponseIsSuccessful();
        $body = $this->payload($client);
        self::assertSame([], $body['entries']);
    }

    public function testMarkReadFlipsMatchesUpToTheWatermarkOnly(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('mark-read-watermark@example.com');
        $headers = $this->jsonBearerFor($user);
        $feed = $this->seedSubscribedFeed($user);
        $old = $this->seedEntry($feed, 'Climate old', new \DateTimeImmutable('2026-07-05T00:00:00Z'));
        $new = $this->seedEntry($feed, 'Climate new', new \DateTimeImmutable('2026-07-15T00:00:00Z'));
        $search = new SavedSearch($user, 'climate', false);
        $this->entityManager()->persist($search);
        $this->entityManager()->flush();
        $this->member($search, $old);
        $this->member($search, $new);

        $client->request(
            'POST',
            '/api/entries/saved-searches/mark-read',
            server: $headers,
            content: json_encode(['until' => '2026-07-10T00:00:00+00:00'], \JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(204);

        $client->request('GET', '/api/entries/saved-searches?unread=1', server: $headers);
        $body = $this->payload($client);
        self::assertIsArray($body['entries']);
        $titles = array_column($body['entries'], 'title');
        self::assertSame(['Climate new'], $titles);
    }

    public function testAnotherUsersSavedSearchesAreNotUsed(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('idor-victim@example.com');
        $stranger = $this->factory()->create('idor-stranger@example.com');
        $headers = $this->jsonBearerFor($user);
        $feed = $this->seedSubscribedFeed($user);
        $this->seedEntry($feed, 'Climate report', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager()->persist(new SavedSearch($stranger, 'climate', false));
        $this->entityManager()->flush();

        $client->request('GET', '/api/entries/saved-searches', server: $headers);

        self::assertResponseIsSuccessful();
        $body = $this->payload($client);
        self::assertSame([], $body['entries']);
    }

    public function testMarkOneReadFlipsOnlyThatSearchesMembersUpToTheWatermark(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('mark-one-watermark@example.com');
        $headers = $this->jsonBearerFor($user);
        $feed = $this->seedSubscribedFeed($user);
        $old = $this->seedEntry($feed, 'Climate old', new \DateTimeImmutable('2026-07-05T00:00:00Z'));
        $new = $this->seedEntry($feed, 'Climate new', new \DateTimeImmutable('2026-07-15T00:00:00Z'));
        $other = $this->seedEntry($feed, 'Rocket now', new \DateTimeImmutable('2026-07-06T00:00:00Z'));
        $climate = new SavedSearch($user, 'climate', false);
        $rocket = new SavedSearch($user, 'rocket', false);
        $this->entityManager()->persist($climate);
        $this->entityManager()->persist($rocket);
        $this->entityManager()->flush();
        $this->member($climate, $old);
        $this->member($climate, $new);
        $this->member($rocket, $other);

        $client->request(
            'POST',
            '/api/entries/saved-searches/' . $climate->getId() . '/mark-read',
            server: $headers,
            content: json_encode(['until' => '2026-07-10T00:00:00+00:00'], \JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(204);

        $client->request('GET', '/api/entries/saved-searches?unread=1', server: $headers);
        $body = $this->payload($client);
        self::assertIsArray($body['entries']);
        $titles = array_column($body['entries'], 'title');
        sort($titles);
        self::assertSame(['Climate new', 'Rocket now'], $titles);
    }

    public function testMarkOneReadIsNotFoundForAnotherUsersSearch(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('mark-one-idor-victim@example.com');
        $stranger = $this->factory()->create('mark-one-idor-stranger@example.com');
        $headers = $this->jsonBearerFor($user);
        $strangerSearch = new SavedSearch($stranger, 'climate', false);
        $this->entityManager()->persist($strangerSearch);
        $this->entityManager()->flush();

        $client->request(
            'POST',
            '/api/entries/saved-searches/' . $strangerSearch->getId() . '/mark-read',
            server: $headers,
            content: json_encode(['until' => '2026-07-10T00:00:00+00:00'], \JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(404);
    }

    public function testListsOldestFirstWhenAsked(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('saved-oldest@example.com');
        $headers = $this->jsonBearerFor($user);
        $search = $this->seedTwoClimateMembers($user);

        foreach (['/api/entries/saved-searches', '/api/entries/saved-searches/' . $search->getId()] as $path) {
            $client->request('GET', $path . '?order=asc', server: $headers);
            self::assertResponseIsSuccessful();
            $body = $this->payload($client);
            self::assertIsArray($body['entries']);
            self::assertSame(['Climate earlier', 'Climate later'], array_column($body['entries'], 'title'), $path);
        }
    }

    public function testPagesOldestFirst(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('saved-oldest-pages@example.com');
        $headers = $this->jsonBearerFor($user);
        $this->seedTwoClimateMembers($user);

        $client->request('GET', '/api/entries/saved-searches?order=asc&limit=1', server: $headers);
        $page1 = $this->payload($client);
        self::assertIsArray($page1['entries']);
        self::assertSame(['Climate earlier'], array_column($page1['entries'], 'title'));
        self::assertIsString($page1['nextCursor']);

        $client->request(
            'GET',
            '/api/entries/saved-searches?order=asc&limit=1&cursor=' . urlencode($page1['nextCursor']),
            server: $headers,
        );
        $page2 = $this->payload($client);
        self::assertIsArray($page2['entries']);
        self::assertSame(['Climate later'], array_column($page2['entries'], 'title'));
    }

    public function testRejectsAnUnknownOrder(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('saved-bad-order@example.com');

        $client->request('GET', '/api/entries/saved-searches?order=sideways', server: $this->jsonBearerFor($user));

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['order' => ['Unknown order. Use one of: desc, asc.']], $this->payload($client)['errors']);
    }
}
