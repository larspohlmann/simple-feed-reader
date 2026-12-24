<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\CanonicalItem;
use App\Entity\Discussion;
use App\Entity\DiscussionCounts;
use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryState;
use App\Entity\EntryText;
use App\Entity\Feed;
use App\Entity\Headline;
use App\Entity\ImageRendition;
use App\Entity\Label;
use App\Entity\LabelStyle;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Entity\PostCommunity;
use App\Entity\QuotedPostContent;
use App\Entity\RecommendationItem;
use App\Entity\RecommendationRun;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchEntry;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\CommentsLoad;
use App\Enum\RecommendationEngineKind;
use App\Repository\EntryStateRepository;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\LemmyPostCopies;
use App\Tests\Support\LemmyPostEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\ReadsEntryStates;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\SeedsFeedEntries;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\SignsReaderUrls;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class EntryControllerTest extends ApiTestCase
{
    use NamesLabels;
    use ReadsEntryStates;
    use SeedsFeedEntries;
    use SignsReaderUrls;

    /**
     * A single-entry feed sharing $urlHash with another feed seeded the same
     * way, for asserting the cross-feed duplicate-collapse footer.
     */
    private function seedFeedWithMatchingEntry(
        User $user,
        string $feedTitle,
        string $urlHash,
        \DateTimeImmutable $effectiveDate,
    ): Entry {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $feed = new Feed('https://example.com/dup-feed-' . uniqid('', true) . '.xml');
        $feed->setTitle($feedTitle);
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));

        $entry = new Entry(
            $feed,
            'dup-guid-' . uniqid('', true),
            'https://tagesschau.de/x',
            $feedTitle . ' entry',
            $effectiveDate,
            $effectiveDate,
            $urlHash,
        );
        $entityManager->persist($entry);
        $entityManager->flush();

        return $entry;
    }

    private function seedEntryWithDiscussion(User $user, Discussion $discussion): int
    {
        $entry = $this->persistSubscribedEntry($user, 'discussion-1');
        $entry->setDiscussion($discussion);
        $this->entityManager()->flush();

        return $entry->requireId();
    }

    private function persistSubscribedEntry(User $user, string $guid): Entry
    {
        $entityManager = $this->entityManager();
        $july1 = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $feed = new Feed('https://example.com/' . $guid . '-feed.xml');
        $feed->setTitle('Seeded');
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, $july1));
        $entry = new Entry($feed, $guid, 'https://example.com/1', 'Post', $july1, $july1);
        $entityManager->persist($entry);

        return $entry;
    }

    private function seedDebugEnabledSettings(User $user): void
    {
        RecommendationRunFixtures::fromContainer(self::getContainer())->debugEnabledSettings($user);
    }

    private function seedShowScoreAndReasonsSettings(User $user): void
    {
        RecommendationRunFixtures::fromContainer(self::getContainer())->showScoreAndReasonsEnabledSettings($user);
    }

    private function seedSavedSearchMembership(User $user, string $term, Entry $entry): SavedSearch
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $search = new SavedSearch($user, $term, false);
        $entityManager->persist($search);
        $entityManager->flush();
        $search->setSlug($search->getId() . '-' . $term);
        $entityManager->persist(new SavedSearchEntry($search, $entry, new \DateTimeImmutable('2026-09-22T10:00:00Z')));
        $entityManager->flush();

        return $search;
    }

    public function testAnonymousIsRejected(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/entries');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testListsNewestFirstWithState(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-list@example.com');
        $this->seedFeedWithEntries($user, 3);

        $client->request('GET', '/api/entries', server: $headers);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entries']);
        self::assertCount(3, $body['entries']);
        $first = $body['entries'][0];
        self::assertIsArray($first);
        self::assertSame('Post 3', $first['title']);
        self::assertFalse($first['isHidden']);
        self::assertFalse($first['isViewed']);
        self::assertSame('Seeded', $first['source']);
        self::assertSame('https://icon.example.com/f.png', $first['faviconUrl']);
        self::assertArrayHasKey('nextCursor', $body);
        self::assertNull($body['nextCursor']);
    }

    public function testListRowsCarryNoPerUserState(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-list-no-state@example.com');
        $this->seedFeedWithEntries($user, 2);

        $client->request('GET', '/api/entries', server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entries']);
        self::assertCount(2, $body['entries']);
        foreach ($body['entries'] as $row) {
            self::assertIsArray($row);
            self::assertArrayNotHasKey('isFavorite', $row);
            self::assertArrayHasKey('isHidden', $row);
            self::assertArrayHasKey('isViewed', $row);
        }
    }

    private function seedLinkCards(Entry $entry): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $second = new LinkCardContent('https://b.test/2', 'Second', null, null, 'B');
        $first = new LinkCardContent('https://a.test/1', 'First', 'About it', 'https://a.test/i.jpg', 'A');
        $entityManager->persist(new LinkCard($entry, 1, SharedLinks::of($entityManager, $second)));
        $entityManager->persist(new LinkCard($entry, 0, SharedLinks::of($entityManager, $first)));
        $entityManager->flush();
    }

    private function entryWithGuid(Subscription $subscription, string $guid): Entry
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entry = $entityManager->getRepository(Entry::class)
            ->findOneBy(['feed' => $subscription->getFeed(), 'guid.value' => $guid]);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry;
    }

    /** @return list<array<string, mixed>> */
    private function expectedLinkCards(): array
    {
        return [
            [
                'url' => 'https://a.test/1',
                'title' => 'First',
                'description' => 'About it',
                'imageUrl' => 'https://a.test/i.jpg',
                'siteName' => 'A',
                'readerToken' => $this->cardTokenFor('https://a.test/1'),
            ],
            [
                'url' => 'https://b.test/2',
                'title' => 'Second',
                'description' => null,
                'imageUrl' => null,
                'siteName' => 'B',
                'readerToken' => $this->cardTokenFor('https://b.test/2'),
            ],
        ];
    }

    public function testEntryListCarriesLinkCardsInPositionOrderAndEmptyOtherwise(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-list-link-cards@example.com');
        $subscription = $this->seedFeedWithEntries($user, 2);
        $this->seedLinkCards($this->entryWithGuid($subscription, 'g2'));

        $client->request('GET', '/api/entries', server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entries']);
        [$newest, $oldest] = $body['entries'];
        self::assertIsArray($newest);
        self::assertIsArray($oldest);
        self::assertSame($this->expectedLinkCards(), $newest['linkCards']);
        self::assertSame([], $oldest['linkCards']);
    }

    public function testTwoPostsSharingAUrlShowOneCard(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-shared-link-cards@example.com');
        $subscription = $this->seedFeedWithEntries($user, 2);
        $this->seedLinkCards($this->entryWithGuid($subscription, 'g1'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->persist(new LinkCard(
            $this->entryWithGuid($subscription, 'g2'),
            0,
            SharedLinks::of($entityManager, new LinkCardContent('https://a.test/1', 'Later', 'Other', null, 'Z')),
        ));
        $entityManager->flush();

        $client->request('GET', '/api/entries', server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entries']);
        [$newest, $oldest] = $body['entries'];
        self::assertIsArray($newest);
        self::assertIsArray($oldest);
        self::assertSame([$this->expectedLinkCards()[0]], $newest['linkCards']);
        self::assertSame($this->expectedLinkCards(), $oldest['linkCards']);
    }

    public function testAQuotedCardKeepsItsJsonShape(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-quoted-link-card@example.com');
        $entry = $this->entryWithGuid($this->seedFeedWithEntries($user, 1), 'g1');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entry->shareQuotedPost(
            new QuotedPostContent('https://q.test/1', 'Q', 'q.test', null, null, 'quoted', [], null),
            SharedLinks::of(
                $entityManager,
                new LinkCardContent('https://a.test/1', 'First', 'About it', 'https://a.test/i.jpg', 'A'),
            ),
        );
        $entityManager->flush();

        $client->request('GET', "/api/entries/{$entry->getId()}", server: $headers);

        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entry']);
        self::assertIsArray($body['entry']['quote']);
        self::assertSame($this->expectedLinkCards()[0], $body['entry']['quote']['linkCard']);
    }

    public function testGetCarriesLinkCardsAndEmptyWhenThereAreNone(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-get-link-cards@example.com');
        $subscription = $this->seedFeedWithEntries($user, 2);
        $withCards = $this->entryWithGuid($subscription, 'g2');
        $this->seedLinkCards($withCards);
        $without = $this->entryWithGuid($subscription, 'g1');

        $client->request('GET', "/api/entries/{$withCards->getId()}", server: $headers);
        $cards = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $client->request('GET', "/api/entries/{$without->getId()}", server: $headers);
        $none = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertIsArray($cards);
        self::assertIsArray($none);
        self::assertIsArray($cards['entry']);
        self::assertIsArray($none['entry']);
        self::assertSame($this->expectedLinkCards(), $cards['entry']['linkCards']);
        self::assertSame([], $none['entry']['linkCards']);
    }

    public function testEntryStateCarriesSavedSearchMembership(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-list-saved-search@example.com');
        $subscription = $this->seedFeedWithEntries($user, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entry = $entityManager->getRepository(Entry::class)->findOneBy(['feed' => $subscription->getFeed()]);
        self::assertInstanceOf(Entry::class, $entry);
        $search = $this->seedSavedSearchMembership($user, 'post', $entry);

        $client->request('GET', '/api/entries', server: $headers);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entries']);
        $first = $body['entries'][0];
        self::assertIsArray($first);
        self::assertIsInt($first['id']);
        self::assertSame(
            [['id' => $search->getId(), 'slug' => $search->getSlug(), 'term' => $search->getTerm()]],
            $this->fetchEntryStates($client, $headers, [$first['id']])[$first['id']]['savedSearches'],
        );
    }

    public function testListEntriesCarryAnExcerptButNoContentHtml(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-excerpt-list@example.com');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $feed = new Feed('https://example.com/excerpt-feed.xml');
        $feed->setTitle('Seeded');
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));
        $july1 = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $entry = new Entry($feed, 'excerpt-1', 'https://example.com/1', 'Post', $july1, $july1);
        $entry->recordText($entry->getText()->withContentHtml('<p>The full body of the article.</p>'));
        $entityManager->persist($entry);
        $entityManager->flush();

        $client->request('GET', '/api/entries', server: $headers);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entries']);
        $first = $body['entries'][0];
        self::assertIsArray($first);
        self::assertArrayNotHasKey('contentHtml', $first);
        self::assertSame('The full body of the article.', $first['excerpt']);
    }

    public function testExposesThePersistedImageOnEachEntry(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-image@example.com');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $feed = new Feed('https://example.com/img-feed.xml');
        $feed->setTitle('Seeded');
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));
        $july1 = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $july2 = new \DateTimeImmutable('2026-07-02T00:00:00Z');
        $withImage = new Entry($feed, 'img-1', 'https://example.com/1', 'Post', $july1, $july1);
        $withImage->getImage()->storePending('https://i.example.com/big.jpg', 948, 474);
        $withImage->getImage()->storeRenditions([
            new ImageRendition('https://i.example.com/big-474.jpg', 474),
            new ImageRendition('https://i.example.com/big.jpg', 948),
        ]);
        $entityManager->persist($withImage);
        $entityManager->persist(new Entry($feed, 'img-2', 'https://example.com/2', 'Post 2', $july2, $july2));
        $entityManager->flush();

        $client->request('GET', '/api/entries', server: $headers);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entries']);
        // Newest first: img-2 (no image), then img-1 (with image).
        [$second, $first] = $body['entries'];
        self::assertIsArray($first);
        self::assertIsArray($second);
        self::assertSame('https://i.example.com/big.jpg', $first['imageUrl']);
        self::assertSame(948, $first['imageWidth']);
        self::assertSame(474, $first['imageHeight']);
        self::assertSame(
            [
                ['url' => 'https://i.example.com/big-474.jpg', 'width' => 474],
                ['url' => 'https://i.example.com/big.jpg', 'width' => 948],
            ],
            $first['imageRenditions'],
        );
        self::assertNull($second['imageUrl']);
        self::assertNull($second['imageWidth']);
        self::assertNull($second['imageHeight']);
        self::assertSame([], $second['imageRenditions']);
    }

    public function testEntryDuplicatesNameTheOtherFeedAsSource(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-duplicates@example.com');

        $earlier = new \DateTimeImmutable('2026-07-05T09:00:00Z');
        $later = new \DateTimeImmutable('2026-07-05T10:00:00Z');
        $this->seedFeedWithMatchingEntry($user, 'Feed A', 'urlhash-dup-x', $earlier);
        $this->seedFeedWithMatchingEntry($user, 'Feed B', 'urlhash-dup-x', $later);

        $client->request('GET', '/api/entries', server: $headers);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entries']);
        self::assertCount(1, $body['entries']);
        $entry = $body['entries'][0];
        self::assertIsArray($entry);
        self::assertIsArray($entry['duplicates']);
        self::assertCount(1, $entry['duplicates']);
        $duplicate = $entry['duplicates'][0];
        self::assertIsArray($duplicate);
        self::assertSame('Feed B', $duplicate['source']);
        self::assertArrayNotHasKey('contentHtml', $duplicate);
        self::assertArrayHasKey('excerpt', $duplicate);
    }

    public function testACrossPostLeaderListsItsCommunitiesWithScoreAndComments(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-cross-posts@example.com');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->persistCrossPost($entityManager, $user, 'games', '2026-11-14T09:00:00Z');
        $member = $this->persistCrossPost($entityManager, $user, 'retrogaming', '2026-11-14T10:00:00Z');
        $member->recordCounts(DiscussionCounts::fromScoreAndComments(12, 3));
        $entityManager->flush();

        $client->request('GET', '/api/entries', server: $headers);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entries']);
        self::assertCount(1, $body['entries']);
        $entry = $body['entries'][0];
        self::assertIsArray($entry);
        self::assertIsArray($entry['duplicates']);
        $duplicate = $entry['duplicates'][0];
        self::assertIsArray($duplicate);
        self::assertIsArray($duplicate['community']);
        self::assertSame('retrogaming', $duplicate['community']['name']);
        self::assertIsInt($duplicate['id']);
        $duplicateState = $this->fetchEntryStates($client, $headers, [$duplicate['id']])[$duplicate['id']];
        self::assertSame(12, $duplicateState['score']);
        self::assertSame(3, $duplicateState['commentCount']);
    }

    private function persistCrossPost(
        EntityManagerInterface $entityManager,
        User $user,
        string $community,
        string $publishedAt,
    ): CanonicalItem {
        $feed = new Feed('https://lemmy.example/c/' . $community . '.xml');
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));
        $page = 'https://lemmy.example/post/' . $community;
        $entry = LemmyPostEntries::buildEntry($feed, $page, publishedAt: $publishedAt);
        $entry->setPublishedAt(new \DateTimeImmutable($publishedAt));
        $item = LemmyPostEntries::linkCrossPost($entityManager, $entry, $page, 'cross-post-hash');
        $entityManager->persist($entry);
        LemmyPostEntries::storeCommunity(
            $entityManager,
            $item,
            PostCommunity::fromIdentityAndUrl($community . '@lemmy.example', 'https://lemmy.example/c/' . $community),
        );

        return $item;
    }

    public function testPaginatesWithCursor(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-page@example.com');
        $this->seedFeedWithEntries($user, 3);

        $client->request('GET', '/api/entries?limit=2', server: $headers);
        $page1 = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($page1);
        self::assertIsArray($page1['entries']);
        self::assertCount(2, $page1['entries']);
        self::assertIsString($page1['nextCursor']);

        $client->request(
            'GET',
            '/api/entries?limit=2&cursor=' . urlencode($page1['nextCursor']),
            server: $headers,
        );
        $page2 = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($page2);
        self::assertIsArray($page2['entries']);
        self::assertCount(1, $page2['entries']);
        $firstOfPage2 = $page2['entries'][0];
        self::assertIsArray($firstOfPage2);
        self::assertSame('Post 1', $firstOfPage2['title']);
        self::assertNull($page2['nextCursor']);
    }

    public function testPaginatesWithoutSkippingOrRepeatingWhenEntriesShareAnEffectiveDate(): void
    {
        // A whole refresh run shares one effective date, so the id embedded in
        // the cursor is the only tiebreaker: if it defaulted to 0 instead of
        // the real row id, the tied group would skip or repeat across pages.
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-tied-cursor@example.com');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $feed = new Feed('https://example.com/tied-feed.xml');
        $feed->setTitle('Tied');
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));

        $tied = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        for ($index = 1; $index <= 3; $index++) {
            $entityManager->persist(
                new Entry($feed, "tied-$index", "https://example.com/tied-$index", "Tied $index", $tied, $tied),
            );
        }
        $entityManager->flush();

        $client->request('GET', '/api/entries?limit=2', server: $headers);
        $page1 = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($page1);
        self::assertIsArray($page1['entries']);
        self::assertCount(2, $page1['entries']);
        self::assertIsString($page1['nextCursor']);

        $client->request(
            'GET',
            '/api/entries?limit=2&cursor=' . urlencode($page1['nextCursor']),
            server: $headers,
        );
        $page2 = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($page2);
        self::assertIsArray($page2['entries']);
        self::assertCount(1, $page2['entries']);

        $titles = array_map(
            static function (mixed $entry): mixed {
                self::assertIsArray($entry);

                return $entry['title'];
            },
            [...$page1['entries'], ...$page2['entries']],
        );
        sort($titles);
        self::assertSame(['Tied 1', 'Tied 2', 'Tied 3'], $titles);
    }

    public function testRejectsUnknownView(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('e-view@example.com'));

        $client->request('GET', '/api/entries?view=bogus', server: $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('validation_error', $body['type']); // uniform with every other invalid field
        self::assertIsArray($body['errors']);
        self::assertSame(
            ['view' => ['Unknown view. Use one of: all, unread, favorites, kept, shared, liked, viewed, for-you.']],
            $body['errors'],
        );
    }

    public function testListsOldestFirstWhenAskedAndPagesOnward(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-oldest@example.com');
        $this->seedFeedWithEntries($user, 3);

        $client->request('GET', '/api/entries?order=asc&limit=2', server: $headers);
        $page1 = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($page1);
        self::assertIsArray($page1['entries']);
        self::assertSame(['Post 1', 'Post 2'], array_column($page1['entries'], 'title'));
        self::assertIsString($page1['nextCursor']);

        $client->request(
            'GET',
            '/api/entries?order=asc&limit=2&cursor=' . urlencode($page1['nextCursor']),
            server: $headers,
        );
        $page2 = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($page2);
        self::assertIsArray($page2['entries']);
        self::assertSame(['Post 3'], array_column($page2['entries'], 'title'));
    }

    /** @return iterable<string, array{string}> */
    public static function unknownOrderUrlProvider(): iterable
    {
        yield 'a date-ordered view' => ['/api/entries?order=up'];
        yield 'the for-you view, which ignores a valid order' => ['/api/entries?view=for-you&order=up'];
    }

    #[DataProvider('unknownOrderUrlProvider')]
    public function testRejectsAnUnknownOrder(string $url): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('e-order@example.com'));

        $client->request('GET', $url, server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('validation_error', $body['type']);
        self::assertSame(['order' => ['Unknown order. Use one of: desc, asc.']], $body['errors']);
    }

    public function testTheForYouViewAcceptsAnOrderItDoesNotApply(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('e-order-for-you@example.com'));

        $client->request('GET', '/api/entries?view=for-you&order=asc', server: $headers);

        self::assertResponseIsSuccessful();
    }

    public function testEveryNamedViewIsAccepted(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-view-all@example.com');
        $this->seedFeedWithEntries($user, 1);

        foreach (['all', 'unread', 'favorites', 'kept', 'viewed', 'for-you'] as $view) {
            $client->request('GET', "/api/entries?view=$view", server: $headers);
            self::assertResponseIsSuccessful("view=$view should be accepted");
        }
    }

    public function testMarkingAnEntryUnreadClearsItsViewedFlag(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-unview@example.com');
        $subscription = $this->seedFeedWithEntries($user, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entry = $entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['feed' => $subscription->getFeed(), 'guid.value' => 'g1']);
        self::assertInstanceOf(Entry::class, $entry);
        $id = $entry->getId();

        // Opening the entry marks it read and viewed.
        $client->request(
            'PATCH',
            "/api/entries/$id/state",
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['isHidden' => true, 'isViewed' => true], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        $client->request('GET', '/api/entries?view=viewed', server: $headers);
        $viewed = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($viewed);
        self::assertIsArray($viewed['entries']);
        self::assertCount(1, $viewed['entries'], 'The opened entry belongs in the viewed list.');

        // Marking it unread must drop it back out of the viewed list.
        $client->request(
            'PATCH',
            "/api/entries/$id/state",
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['isHidden' => false], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        $client->request('GET', '/api/entries?view=viewed', server: $headers);
        $afterUnread = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($afterUnread);
        self::assertIsArray($afterUnread['entries']);
        self::assertCount(0, $afterUnread['entries'], 'Marking unread clears the viewed flag (#478).');
    }

    public function testForYouViewOmitsBothDebugAnnotationsWhenDebugIsOff(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-foryou@example.com');
        $subscription = $this->seedFeedWithEntries($user, 2);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entry = $entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['feed' => $subscription->getFeed(), 'guid.value' => 'g1']);
        self::assertInstanceOf(Entry::class, $entry);
        $entry->recordText($entry->getText()->withContentHtml('<p>For-you body text.</p>'));

        $run = new RecommendationRun($user, new \DateTimeImmutable('2026-08-07T09:00:00Z'));
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete(new \DateTimeImmutable('2026-08-07T09:05:00Z'));
        $entityManager->persist($run);
        $entityManager->persist(new RecommendationItem($run, $entry, 1, 'Matches your interest in g1', 77));
        $entityManager->flush();

        $client->request('GET', '/api/entries?view=for-you', server: $headers);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entries']);
        self::assertCount(1, $body['entries']);
        $first = $body['entries'][0];
        self::assertIsArray($first);
        self::assertSame('Post 1', $first['title']);
        self::assertArrayNotHasKey('contentHtml', $first);
        self::assertSame('For-you body text.', $first['excerpt']);
        // With default settings, neither the reason nor its score is sent.
        self::assertArrayNotHasKey('recommendationReason', $first);
        self::assertArrayNotHasKey('recommendationScore', $first);
        // The run identity and generation time ARE sent with debug off: the run divider is a normal-user feature.
        self::assertSame($run->getId(), $first['runId']);
        self::assertSame('2026-08-07T09:05:00+00:00', $first['runGeneratedAt']);
        self::assertArrayHasKey('nextCursor', $body);
        self::assertNull($body['nextCursor']);
    }

    public function testForYouViewNarrowsToUnreadPicksWhenAsked(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-foryou-unread@example.com');
        $subscription = $this->seedFeedWithEntries($user, 2);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entries = $entityManager
            ->getRepository(Entry::class)
            ->findBy(['feed' => $subscription->getFeed()], ['guid.value' => 'ASC']);

        $run = new RecommendationRun($user, new \DateTimeImmutable('2026-08-07T09:00:00Z'));
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete(new \DateTimeImmutable('2026-08-07T09:05:00Z'));
        $entityManager->persist($run);
        foreach ($entries as $position => $entry) {
            $entityManager->persist(new RecommendationItem($run, $entry, $position + 1, 'reason', 50));
        }
        $entityManager->flush();

        $client->request(
            'PATCH',
            '/api/entries/' . $entries[0]->getId() . '/state',
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['isHidden' => true], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        $client->request('GET', '/api/entries?view=for-you', server: $headers);
        self::assertCount(2, $this->entriesOf($client), 'The unfiltered feed keeps a read pick.');

        $client->request('GET', '/api/entries?view=for-you&unread=1', server: $headers);
        $unread = $this->entriesOf($client);
        self::assertCount(1, $unread);
        $first = $unread[0];
        self::assertIsArray($first);
        self::assertSame($entries[1]->getId(), $first['id']);
    }

    public function testForYouViewWithholdsBothAnnotationsFromDebugAlone(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-foryou-debug@example.com');
        $subscription = $this->seedFeedWithEntries($user, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entry = $entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['feed' => $subscription->getFeed(), 'guid.value' => 'g1']);
        self::assertInstanceOf(Entry::class, $entry);

        $run = new RecommendationRun($user, new \DateTimeImmutable('2026-08-07T09:00:00Z'));
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete(new \DateTimeImmutable('2026-08-07T09:05:00Z'));
        $entityManager->persist($run);
        $entityManager->persist(new RecommendationItem($run, $entry, 1, 'Matches your interest in g1', 42));
        $this->seedDebugEnabledSettings($user);
        $entityManager->flush();

        $client->request('GET', '/api/entries?view=for-you', server: $headers);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entries']);
        $first = $body['entries'][0];
        self::assertIsArray($first);
        // Debug reaches only the per-run call logs, never the feed: no second way to reveal a hidden reason.
        self::assertArrayNotHasKey('recommendationReason', $first);
        self::assertArrayNotHasKey('recommendationScore', $first);
    }

    public function testForYouViewIncludesTheReasonAndItsScoreWhenShowScoreAndReasonsIsEnabled(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-foryou-reasons@example.com');
        $subscription = $this->seedFeedWithEntries($user, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entry = $entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['feed' => $subscription->getFeed(), 'guid.value' => 'g1']);
        self::assertInstanceOf(Entry::class, $entry);

        $run = new RecommendationRun($user, new \DateTimeImmutable('2026-08-07T09:00:00Z'));
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete(new \DateTimeImmutable('2026-08-07T09:05:00Z'));
        $entityManager->persist($run);
        $entityManager->persist(new RecommendationItem($run, $entry, 1, 'Matches your interest in g1', 42));
        $this->seedShowScoreAndReasonsSettings($user);
        $entityManager->flush();

        $client->request('GET', '/api/entries?view=for-you', server: $headers);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entries']);
        $first = $body['entries'][0];
        self::assertIsArray($first);
        // showScoreAndReasons on, debug off: the reason and the score beside it both show, one explanation, one switch.
        self::assertSame('Matches your interest in g1', $first['recommendationReason']);
        self::assertSame(42, $first['recommendationScore']);
    }

    public function testForYouViewPaginatesWithCursor(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-foryou-page@example.com');
        $subscription = $this->seedFeedWithEntries($user, 3);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entries = $entityManager
            ->getRepository(Entry::class)
            ->findBy(['feed' => $subscription->getFeed()], ['guid.value' => 'ASC']);
        self::assertCount(3, $entries);

        $run = new RecommendationRun($user, new \DateTimeImmutable('2026-08-07T09:00:00Z'));
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete(new \DateTimeImmutable('2026-08-07T09:05:00Z'));
        $entityManager->persist($run);
        foreach ($entries as $position => $entry) {
            $entityManager->persist(new RecommendationItem($run, $entry, $position + 1, "reason $position"));
        }
        $entityManager->flush();

        $client->request('GET', '/api/entries?view=for-you&limit=2', server: $headers);
        $page1 = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($page1);
        self::assertIsArray($page1['entries']);
        self::assertCount(2, $page1['entries']);
        self::assertIsString($page1['nextCursor']);

        $client->request(
            'GET',
            '/api/entries?view=for-you&limit=2&cursor=' . urlencode($page1['nextCursor']),
            server: $headers,
        );
        $page2 = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($page2);
        self::assertIsArray($page2['entries']);
        self::assertCount(1, $page2['entries']);
        self::assertNull($page2['nextCursor']);
    }

    public function testForYouViewWithAMalformedCursorDegradesToTheFirstPageInsteadOfErroring(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-foryou-badcursor@example.com');
        $subscription = $this->seedFeedWithEntries($user, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entry = $entityManager->getRepository(Entry::class)->findOneBy(['feed' => $subscription->getFeed()]);
        self::assertInstanceOf(Entry::class, $entry);

        $run = new RecommendationRun($user, new \DateTimeImmutable('2026-08-07T09:00:00Z'));
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete(new \DateTimeImmutable('2026-08-07T09:05:00Z'));
        $entityManager->persist($run);
        $entityManager->persist(new RecommendationItem($run, $entry, 1, 'reason'));
        $entityManager->flush();

        // A stale/garbled cursor from an old session must degrade to the
        // first page — the for-you view never validates its cursor the way
        // the main list does, unlike EntryCursor's strict 422.
        $client->request('GET', '/api/entries?view=for-you&cursor=not-a-cursor', server: $headers);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entries']);
        self::assertCount(1, $body['entries']);
    }

    public function testInvalidCursorIsRejected(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('e-cursor@example.com'));

        $client->request('GET', '/api/entries?cursor=not-a-cursor', server: $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('validation_error', $body['type']);
        self::assertIsArray($body['errors']);
        self::assertArrayHasKey('cursor', $body['errors']);
    }

    public function testPatchStateLazilyCreatesAndReturnsState(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-patch@example.com');
        $subscription = $this->seedFeedWithEntries($user, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entryId = $entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['feed' => $subscription->getFeed()])?->getId();
        self::assertNotNull($entryId);

        $client->request(
            'PATCH',
            "/api/entries/$entryId/state",
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['isHidden' => true, 'isFavorite' => true], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['state']);
        self::assertTrue($body['state']['isHidden']);
        self::assertTrue($body['state']['isFavorite']);
        self::assertFalse($body['state']['isKept']);
        self::assertNotNull($body['state']['hiddenAt']);
    }

    public function testPatchStateUnreadClearsReadAt(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-unread@example.com');
        $subscription = $this->seedFeedWithEntries($user, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entryId = $entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['feed' => $subscription->getFeed()])?->getId();
        self::assertNotNull($entryId);

        $client->request(
            'PATCH',
            "/api/entries/$entryId/state",
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['isHidden' => true], \JSON_THROW_ON_ERROR),
        );
        $client->request(
            'PATCH',
            "/api/entries/$entryId/state",
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['isHidden' => false], \JSON_THROW_ON_ERROR),
        );
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['state']);
        self::assertFalse($body['state']['isHidden']);
        self::assertNull($body['state']['hiddenAt']);
    }

    public function testPatchStateMarksViewed(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-viewed@example.com');
        $subscription = $this->seedFeedWithEntries($user, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entryId = $entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['feed' => $subscription->getFeed()])?->getId();
        self::assertNotNull($entryId);

        $client->request(
            'PATCH',
            "/api/entries/$entryId/state",
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: '{"isViewed":true}',
        );

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['state']);
        self::assertTrue($body['state']['isViewed']);
        self::assertNotNull($body['state']['viewedAt']);
        // Viewing reads the entry (the subset invariant, enforced on flush).
        self::assertTrue($body['state']['isHidden']);
    }

    public function testPatchStateUnviewingKeepsTheEntryRead(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-unview@example.com');
        $subscription = $this->seedFeedWithEntries($user, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entryId = $entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['feed' => $subscription->getFeed()])?->getId();
        self::assertNotNull($entryId);

        // Viewing reads the entry (the subset invariant).
        $viewed = $this->markViewed($client, $headers, (int) $entryId);
        self::assertTrue($viewed['isViewed']);
        self::assertTrue($viewed['isHidden']);

        // Un-ticking clears viewed but leaves the entry read: hiding from the unread list is sticky.
        $client->request(
            'PATCH',
            "/api/entries/$entryId/state",
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: '{"isViewed":false}',
        );
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['state']);
        self::assertFalse($body['state']['isViewed']);
        self::assertTrue($body['state']['isHidden']);
    }

    public function testMarkingViewedKeepsAWatermarkReadEntryRead(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-viewed-watermark@example.com');
        $subscription = $this->seedFeedWithEntries($user, 3);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entryId = $entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['feed' => $subscription->getFeed()])?->getId();
        self::assertNotNull($entryId);

        $client->request(
            'POST',
            '/api/entries/mark-read',
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['scope' => 'all', 'until' => '2026-08-01T00:00:00Z'], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame(0, $this->unreadCountOf($client, $headers, $subscription->requireId()));

        // The sweep leaves these entries sparse: they are read by the
        // watermark alone. Materialising a state row must not resurrect them.
        $client->request(
            'PATCH',
            "/api/entries/$entryId/state",
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: '{"isViewed":true}',
        );
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['state']);
        self::assertTrue($body['state']['isViewed']);
        self::assertTrue($body['state']['isHidden']);
        self::assertSame('2026-08-01T00:00:00+00:00', $body['state']['hiddenAt']);

        $client->request('GET', '/api/entries', server: $headers);
        $list = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($list);
        self::assertIsArray($list['entries']);
        foreach ($list['entries'] as $entry) {
            self::assertIsArray($entry);
            self::assertTrue($entry['isHidden'], 'Every swept entry must stay read.');
        }

        self::assertSame(0, $this->unreadCountOf($client, $headers, $subscription->requireId()));
    }

    public function testMarkingViewedReadsTheEntryEvenAboveTheWatermark(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-viewed-boundary@example.com');
        $subscription = $this->seedFeedWithEntries($user, 3);

        // Sweep to exactly the second entry's date: entry 2 is read (the
        // watermark is inclusive), entry 3 is not.
        $client->request(
            'POST',
            '/api/entries/mark-read',
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['scope' => 'all', 'until' => '2026-07-02T00:00:00Z'], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $onTheWatermark = $this->entryIdOf($subscription, 'g2');
        $aboveTheWatermark = $this->entryIdOf($subscription, 'g3');

        self::assertTrue($this->markViewed($client, $headers, $onTheWatermark)['isHidden']);

        // Above the watermark the sweep left it unread, but viewing reads it now: viewed is never true while read is
        // false.
        $above = $this->markViewed($client, $headers, $aboveTheWatermark);
        self::assertTrue($above['isHidden']);
        self::assertNotNull($above['hiddenAt']);
    }

    private function entryIdOf(Subscription $subscription, string $guid): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entry = $entityManager->getRepository(Entry::class)->findOneBy([
            'feed' => $subscription->getFeed(),
            'guid.value' => $guid,
        ]);
        self::assertInstanceOf(Entry::class, $entry);

        $id = $entry->getId();
        if (null === $id) {
            self::fail("The seeded entry $guid has no id.");
        }

        return $id;
    }

    /**
     * @param array<string,string> $headers
     *
     * @return array<string,mixed> the state the API reports back
     */
    private function markViewed(KernelBrowser $client, array $headers, int $entryId): array
    {
        $client->request(
            'PATCH',
            "/api/entries/$entryId/state",
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: '{"isViewed":true}',
        );
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        /** @var array<string,mixed> $state */
        $state = $body['state'];

        return $state;
    }

    /**
     * @param array<string,string> $headers
     */
    private function unreadCountOf(KernelBrowser $client, array $headers, int $subscriptionId): int
    {
        $client->request('GET', '/api/subscriptions', server: $headers);
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['subscriptions']);
        foreach ($body['subscriptions'] as $subscription) {
            self::assertIsArray($subscription);
            if ($subscription['id'] === $subscriptionId) {
                self::assertIsInt($subscription['unreadCount']);

                return $subscription['unreadCount'];
            }
        }

        self::fail("No subscription $subscriptionId in the list.");
    }

    public function testViewedSurvivesOtherStatePatches(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-viewed-keep@example.com');
        $subscription = $this->seedFeedWithEntries($user, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entryId = $entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['feed' => $subscription->getFeed()])?->getId();
        self::assertNotNull($entryId);

        $client->request(
            'PATCH',
            "/api/entries/$entryId/state",
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: '{"isViewed":true}',
        );
        $client->request(
            'PATCH',
            "/api/entries/$entryId/state",
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: '{"isHidden":true,"isFavorite":true}',
        );

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['state']);
        self::assertTrue($body['state']['isViewed']);
        self::assertNotNull($body['state']['viewedAt']);
    }

    /**
     * Each feed's badge counts its own copy of a cross-feed duplicate. Hiding the survivor alone would leave the
     * sibling's copy unread, so isHidden mirrors onto the sibling and both badges clear.
     */
    public function testHidingASurvivorMirrorsToTheSiblingSoItsBadgeClearsToo(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-mirror@example.com');

        $earlier = new \DateTimeImmutable('2026-07-05T09:00:00Z');
        $later = new \DateTimeImmutable('2026-07-05T10:00:00Z');
        $survivor = $this->seedFeedWithMatchingEntry($user, 'Feed A', 'urlhash-mirror-x', $earlier);
        $sibling = $this->seedFeedWithMatchingEntry($user, 'Feed B', 'urlhash-mirror-x', $later);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $survivorSubscription = $entityManager->getRepository(Subscription::class)
            ->findOneBy(['user' => $user, 'feed' => $survivor->getFeed()]);
        $siblingSubscription = $entityManager->getRepository(Subscription::class)
            ->findOneBy(['user' => $user, 'feed' => $sibling->getFeed()]);
        self::assertInstanceOf(Subscription::class, $survivorSubscription);
        self::assertInstanceOf(Subscription::class, $siblingSubscription);

        self::assertSame(1, $this->unreadCountOf($client, $headers, $survivorSubscription->requireId()));
        self::assertSame(1, $this->unreadCountOf($client, $headers, $siblingSubscription->requireId()));

        $client->request(
            'PATCH',
            '/api/entries/' . $survivor->getId() . '/state',
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['isHidden' => true], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        self::assertSame(0, $this->unreadCountOf($client, $headers, $survivorSubscription->requireId()));
        self::assertSame(
            0,
            $this->unreadCountOf($client, $headers, $siblingSubscription->requireId()),
            'Hiding the survivor must mirror isHidden onto the sibling copy, so its badge clears too.',
        );
    }

    public function testCannotPatchEntryOfUnsubscribedFeed(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('e-idor@example.com'));
        $stranger = $this->factory()->create('e-owner@example.com');
        $strangerSubscription = $this->seedFeedWithEntries($stranger, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entryId = $entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['feed' => $strangerSubscription->getFeed()])
            ?->getId();
        self::assertNotNull($entryId);

        $client->request(
            'PATCH',
            "/api/entries/$entryId/state",
            server: $headers + ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['isHidden' => true], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testGetReturnsOwnedEntry(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-get@example.com');
        $subscription = $this->seedFeedWithEntries($user, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entryId = $entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['feed' => $subscription->getFeed()])?->getId();
        self::assertNotNull($entryId);

        $client->request('GET', "/api/entries/$entryId", server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entry']);
        self::assertSame($entryId, $body['entry']['id']);
        self::assertSame('Post 1', $body['entry']['title']);
        self::assertSame('Seeded', $body['entry']['source']);
        self::assertFalse($body['entry']['isHidden']);
        self::assertIsArray($body['completed']);
        self::assertSame($entryId, $body['completed']['id']);
        self::assertArrayNotHasKey('isHidden', $body['completed']);
    }

    public function testGetReturnsSavedSearchMembership(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-get-saved-search@example.com');
        $subscription = $this->seedFeedWithEntries($user, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entry = $entityManager->getRepository(Entry::class)->findOneBy(['feed' => $subscription->getFeed()]);
        self::assertInstanceOf(Entry::class, $entry);
        $search = $this->seedSavedSearchMembership($user, 'post', $entry);

        $client->request('GET', "/api/entries/{$entry->getId()}", server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entry']);
        self::assertSame(
            [['id' => $search->getId(), 'slug' => $search->getSlug(), 'term' => $search->getTerm()]],
            $body['entry']['savedSearches'],
        );
    }

    public function testGetReturnsContentHtmlOnTheDetailShape(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-get-detail@example.com');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $feed = new Feed('https://example.com/detail-feed.xml');
        $feed->setTitle('Seeded');
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));
        $july1 = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $entry = new Entry($feed, 'detail-1', 'https://example.com/1', 'Post', $july1, $july1);
        $entry->recordText($entry->getText()->withContentHtml('<p>The full body of the article.</p>'));
        $entityManager->persist($entry);
        $entityManager->flush();
        $entryId = $entry->getId();
        self::assertNotNull($entryId);

        $client->request('GET', "/api/entries/$entryId", server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entry']);
        self::assertSame('<p>The full body of the article.</p>', $body['entry']['contentHtml']);
        self::assertSame('The full body of the article.', $body['entry']['excerpt']);
    }

    public function testDetailServesAStoredBodySanitized(): void
    {
        $body = $this->detailBodyFor('e-san-detail@example.com', '<p id="lead">Body</p><script>alert(1)</script>');

        self::assertSame('<p>Body</p>', $body['entry']['contentHtml']);
    }

    public function testDetailServesABodyOverTheWriteCapWhole(): void
    {
        $body = $this->detailBodyFor('e-san-cap@example.com', '<p>' . str_repeat('a', 160_000) . '</p>');

        self::assertSame(160_007, \strlen((string) $body['entry']['contentHtml']));
    }

    public function testDetailKeepsANullBodyNull(): void
    {
        $body = $this->detailBodyFor('e-san-null@example.com', null);

        self::assertNull($body['entry']['contentHtml']);
    }

    public function testListRowsServeStoredThreadPostsSanitized(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-san-thread@example.com');
        $entityManager = $this->entityManager();
        $entry = $this->persistSubscribedEntry($user, 'san-thread-1');
        $postedAt = new \DateTimeImmutable('2026-07-01T00:05:00Z');
        $feed = $entry->getFeed();
        $continuation = new Entry($feed, 'san-thread-2', 'https://x.example/2', 'Two', $postedAt, $postedAt);
        $continuation->recordText(new EntryText(null, '<p name="n">two</p><script>x()</script>'));
        $continuation->setParent($entry);
        $entry->selectDiscussionCounts()->recordSelfReplyCount(1);
        $entityManager->persist($continuation);
        $entityManager->flush();

        $client->request('GET', '/api/entries', server: $headers);

        self::assertResponseIsSuccessful();
        /** @var array{entries: list<array{thread: list<array{html: string}>}>} $body */
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('<p>two</p>', $body['entries'][0]['thread'][0]['html']);
    }

    /** @return array{entry: array{contentHtml: string|null}} */
    private function detailBodyFor(string $email, ?string $contentHtml): array
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser($email);
        $entry = $this->persistSubscribedEntry($user, 'detail-' . $email);
        $entry->recordText($entry->getText()->withContentHtml($contentHtml));
        $this->entityManager()->flush();

        $client->request('GET', '/api/entries/' . $entry->requireId(), server: $headers);

        self::assertResponseIsSuccessful();
        /** @var array{entry: array{contentHtml: string|null}} $body */
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $body;
    }

    public function testGetReturnsTheDiscussionUrlAndCommentsLoad(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-get-discussion@example.com');
        $entryId = $this->seedEntryWithDiscussion(
            $user,
            Discussion::withCommentsFeed('https://t.example/1', 'https://t.example/1/.rss', CommentsLoad::Auto),
        );

        $client->request('GET', "/api/entries/$entryId", server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entry']);
        self::assertSame('https://t.example/1', $body['entry']['discussionUrl']);
        self::assertSame('auto', $body['entry']['comments']);
    }

    public function testGetReturnsNullDiscussionFieldsWhenAbsent(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-get-no-discussion@example.com');
        $entryId = $this->seedEntryWithDiscussion($user, Discussion::none());

        $client->request('GET', "/api/entries/$entryId", server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entry']);
        self::assertArrayHasKey('discussionUrl', $body['entry']);
        self::assertNull($body['entry']['discussionUrl']);
        self::assertArrayHasKey('comments', $body['entry']);
        self::assertNull($body['entry']['comments']);
    }

    public function testGetUnsubscribedEntryIs404(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('e-get-idor@example.com'));
        $stranger = $this->factory()->create('e-get-owner@example.com');
        $strangerSubscription = $this->seedFeedWithEntries($stranger, 1);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entryId = $entityManager
            ->getRepository(Entry::class)
            ->findOneBy(['feed' => $strangerSubscription->getFeed()])
            ?->getId();
        self::assertNotNull($entryId);

        $client->request('GET', "/api/entries/$entryId", server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertStringContainsString('"detail":"No such entry."', (string) $client->getResponse()->getContent());
    }

    public function testOpeningAPostSharingALinkWritesNothing(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-get-post@example.com');
        $entryId = $this->seedPostSharingALink($user);

        $client->request('GET', "/api/entries/$entryId", server: $headers);

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['entry']);
        self::assertFalse($body['entry']['pending']);
        self::assertSame('<p>Worth a read: https://example.com/story</p>', $body['entry']['contentHtml']);
        self::assertSame(0, $this->queuedRowsFor($entryId));
    }

    private function queuedRowsFor(int $entryId): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return \count($entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM share_enrichment WHERE entry_id = ?',
            [$entryId],
        ));
    }

    private function seedPostSharingALink(User $user): int
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $feed = new Feed('https://mastodon.example/@someone-' . uniqid('', true) . '.rss');
        $entityManager->persist($feed);
        $entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')));
        $july1 = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $post = new Entry($feed, 'https://mastodon.example/@someone/1', null, 'Post', $july1, $july1);
        $post->recordText($post->getText()->withContentHtml('<p>Worth a read: https://example.com/story</p>'));
        $post->setHeadline(Headline::derived('Post'));
        $entityManager->persist($post);
        $entityManager->flush();

        return $post->requireId();
    }

    public function testGetMissingEntryIs404(): void
    {
        $client = self::createClient();
        $headers = $this->bearerFor($this->factory()->create('e-get-missing@example.com'));

        $client->request('GET', '/api/entries/99999999', server: $headers);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testMarkingACopyUnreadMarksItsCopyUnread(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-copy-unread@example.com');
        $copies = LemmyPostCopies::persistPair($this->entityManager(), $user);
        $id = $copies->localCopy->requireId();
        foreach ([true, false] as $isHidden) {
            $client->request(
                'PATCH',
                "/api/entries/$id/state",
                server: $headers + ['CONTENT_TYPE' => 'application/json'],
                content: json_encode(['isHidden' => $isHidden], \JSON_THROW_ON_ERROR),
            );
            self::assertResponseIsSuccessful();
            self::assertSame($isHidden, $this->findState($user, $copies->allCopy)?->isHidden());
        }
    }

    public function testBothCopiesOfOnePostNameTheSameItemAndShareItsFacts(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-item-id@example.com');
        $entityManager = $this->entityManager();
        $copies = LemmyPostCopies::persistPair($entityManager, $user);
        $item = $copies->localCopy->getCanonicalItem();
        self::assertNotNull($item);
        $item->recordCounts(DiscussionCounts::fromScoreAndComments(12, 5));
        $entityManager->flush();

        $entries = array_map(static function (Entry $copy) use ($client, $headers): array {
            $client->request('GET', "/api/entries/{$copy->requireId()}", server: $headers);
            $decoded = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertIsArray($decoded['entry']);

            return $decoded['entry'];
        }, [$copies->localCopy, $copies->allCopy]);

        self::assertSame($item->requireId(), $entries[0]['canonicalItemId']);
        foreach (['canonicalItemId', 'score', 'commentCount', 'myVote'] as $field) {
            self::assertSame($entries[0][$field], $entries[1][$field], $field);
        }
        self::assertSame(5, $entries[0]['commentCount']);
    }

    public function testAnArticleHasNoItemId(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-no-item-id@example.com');
        $subscription = $this->seedFeedWithEntries($user, 1);
        $article = $this->entryWithGuid($subscription, 'g1');

        $client->request('GET', "/api/entries/{$article->getId()}", server: $headers);
        $decoded = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);
        self::assertIsArray($decoded['entry']);
        self::assertArrayHasKey('canonicalItemId', $decoded['entry']);
        self::assertNull($decoded['entry']['canonicalItemId']);
    }

    public function testStateRowsCarryTheirLabelsInTheUsersOrder(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-list-labels@example.com');
        $entry = $this->entryWithGuid($this->seedFeedWithEntries($user, 2), 'g2');
        $readLater = $this->labelNamed($user, 'Read later');
        $readLater->setPosition(1);
        $work = $this->labelNamed($user, 'work');
        $work->setPosition(0);
        $this->attachLabel($entry, $readLater);
        $this->attachLabel($entry, $work);

        $client->request('GET', '/api/entries', server: $headers);

        [$newest, $oldest] = $this->entriesOf($client);
        self::assertIsArray($newest);
        self::assertIsArray($oldest);
        self::assertIsInt($newest['id']);
        self::assertIsInt($oldest['id']);
        $states = $this->fetchEntryStates($client, $headers, [$newest['id'], $oldest['id']]);
        self::assertIsArray($states[$newest['id']]['labels']);
        self::assertSame(['work', 'Read later'], array_column($states[$newest['id']]['labels'], 'name'));
        self::assertSame([], $states[$oldest['id']]['labels']);
    }

    public function testStateRowLabelsCarryTheirStyle(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-list-label-style@example.com');
        $entry = $this->entryWithGuid($this->seedFeedWithEntries($user, 1), 'g1');
        $label = $this->labelNamed($user, 'Recipes');
        $label->restyle(new LabelStyle('#ff8800', 'restaurant'));
        $this->attachLabel($entry, $label);

        $client->request('GET', '/api/entries', server: $headers);

        [$row] = $this->entriesOf($client);
        self::assertIsArray($row);
        self::assertIsInt($row['id']);
        self::assertSame(
            [['id' => $label->requireId(), 'name' => 'Recipes', 'color' => '#ff8800', 'icon' => 'restaurant']],
            $this->fetchEntryStates($client, $headers, [$row['id']])[$row['id']]['labels'],
        );
    }

    public function testAnotherUsersLabelsNeverShow(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-list-labels-mine@example.com');
        $other = $this->factory()->create('e-list-labels-theirs@example.com');
        $entry = $this->entryWithGuid($this->seedFeedWithEntries($user, 1), 'g1');
        $this->attachLabel($entry, $this->labelNamed($other, 'Read later'));

        $client->request('GET', '/api/entries', server: $headers);

        [$row] = $this->entriesOf($client);
        self::assertIsArray($row);
        self::assertIsInt($row['id']);
        self::assertSame([], $this->fetchEntryStates($client, $headers, [$row['id']])[$row['id']]['labels']);
    }

    public function testEntryDetailCarriesLabels(): void
    {
        $client = self::createClient();
        [$headers, $user] = $this->bearerAndUser('e-detail-labels@example.com');
        $entry = $this->entryWithGuid($this->seedFeedWithEntries($user, 1), 'g1');
        $label = $this->labelNamed($user, 'Read later');
        $this->attachLabel($entry, $label);

        $client->request('GET', "/api/entries/{$entry->requireId()}", server: $headers);

        self::assertResponseIsSuccessful();
        $decoded = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['entry']);
        self::assertSame(
            [['id' => $label->requireId(), 'name' => 'Read later', 'color' => null, 'icon' => null]],
            $decoded['entry']['labels'],
        );
    }

    private function attachLabel(Entry $entry, Label $label): void
    {
        $this->entityManager()->persist(new EntryLabel($label, $entry, new \DateTimeImmutable('2026-12-24T10:00:00Z')));
        $this->entityManager()->flush();
    }

    private function findState(User $user, Entry $entry): ?EntryState
    {
        $states = self::getContainer()->get(EntryStateRepository::class);
        self::assertInstanceOf(EntryStateRepository::class, $states);

        return $states->findOneForUserEntry($user->requireId(), $entry->requireId());
    }
}
