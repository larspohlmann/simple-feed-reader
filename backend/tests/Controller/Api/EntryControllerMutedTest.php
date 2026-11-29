<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\MutedTerm;
use App\Entity\Subscription;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\MutedTermKind;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\StateMarks;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class EntryControllerMutedTest extends ApiTestCase
{
    use MutesEntries;

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private User $user;

    /** @var array<string, string> */
    private array $headers;

    private Feed $feed;

    private Tag $tag;

    private MutedTerm $term;

    private Entry $newestMuted;

    private Entry $starredMuted;

    private Entry $plain;

    private Entry $readMuted;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = $this->entityManager();
        $this->user = $this->factory()->create('muted-listing@example.com');
        $this->headers = $this->bearerFor($this->user);
        $this->feed = $this->persistFeed('https://muted-listing.example/feed.xml');
        $this->tag = $this->subscribeTagged($this->feed);
        $this->term = $this->persistMutedTerm($this->user, MutedTermKind::Words, '(g+)');

        $this->newestMuted = $this->persistDatedEntry($this->feed, 'A', '2026-11-29 04:00:00');
        $this->plain = $this->persistDatedEntry($this->feed, 'C', '2026-11-29 03:00:00');
        $this->starredMuted = $this->persistDatedEntry($this->feed, 'B', '2026-11-29 02:00:00');
        $this->readMuted = $this->persistDatedEntry($this->feed, 'E', '2026-11-29 01:00:00');
        foreach ([$this->newestMuted, $this->starredMuted, $this->readMuted] as $entry) {
            $this->muteEntry($this->user, $entry, $this->term);
        }
        $this->entityManager->persist(StateMarks::markFavorite(new EntryState($this->user, $this->starredMuted)));
        $read = new EntryState($this->user, $this->readMuted);
        $read->hide(new \DateTimeImmutable('2026-11-29 05:00:00'));
        $this->entityManager->persist($read);
        $this->entityManager->flush();
    }

    public function testTheFirstPageCarriesMutedCount(): void
    {
        $page = $this->fetchPage('');

        self::assertSame(2, $page['mutedCount']);
        self::assertSame($this->collectEntryIds([$this->plain, $this->starredMuted]), self::collectIds($page));
    }

    public function testTheUnreadPageCountsOnlyUnreadMutes(): void
    {
        self::assertSame(1, $this->fetchPage('&view=unread')['mutedCount']);
    }

    public function testALaterPageCarriesNoMutedCount(): void
    {
        $first = $this->fetchPage('&limit=1');
        self::assertIsString($first['nextCursor']);

        $later = $this->fetchPage('&limit=1&cursor=' . rawurlencode($first['nextCursor']));

        self::assertArrayNotHasKey('mutedCount', $later);
        self::assertSame($this->collectEntryIds([$this->starredMuted]), self::collectIds($later));
    }

    public function testTheMutedListShowsWhatTheListHidesWithItsReason(): void
    {
        $page = $this->fetchPage('&muted=1');

        self::assertSame($this->collectEntryIds([$this->newestMuted, $this->readMuted]), self::collectIds($page));
        self::assertIsArray($page['entries']);
        self::assertIsArray($page['entries'][0]);
        self::assertSame(['kind' => 'words', 'term' => '(g+)'], $page['entries'][0]['mutedBy']);
        self::assertArrayNotHasKey('mutedCount', $page);
    }

    public function testTheMutedListFollowsTheReadFilter(): void
    {
        $page = $this->fetchPage('&view=unread&muted=1');

        self::assertSame($this->collectEntryIds([$this->newestMuted]), self::collectIds($page));
    }

    #[DataProvider('views')]
    public function testTheMutedCountMatchesTheMutedList(string $view): void
    {
        $mutedCount = $this->fetchPage('&view=' . $view)['mutedCount'];

        self::assertCount(\is_int($mutedCount) ? $mutedCount : -1, self::collectIds($this->fetchPage(
            '&view=' . $view . '&muted=1',
        )));
    }

    /** @return iterable<string, array{string}> */
    public static function views(): iterable
    {
        yield 'all' => ['all'];
        yield 'unread' => ['unread'];
    }

    public function testTheMutedListPagesWithACursor(): void
    {
        $first = $this->fetchPage('&muted=1&limit=1');
        self::assertIsString($first['nextCursor']);

        $second = $this->fetchPage('&muted=1&limit=1&cursor=' . rawurlencode($first['nextCursor']));

        self::assertSame($this->collectEntryIds([$this->newestMuted]), self::collectIds($first));
        self::assertSame($this->collectEntryIds([$this->readMuted]), self::collectIds($second));
    }

    public function testTheMutedListSkipsCollapse(): void
    {
        $otherFeed = $this->persistFeed('https://muted-listing-copies.example/feed.xml');
        $this->subscribeTagged($otherFeed, $this->tag);
        $copies = [
            $this->persistCopy($this->feed, '2026-11-29 07:00:00'),
            $this->persistCopy($otherFeed, '2026-11-29 06:00:00'),
        ];
        foreach ($copies as $copy) {
            $this->muteEntry($this->user, $copy, $this->term);
        }

        $listed = self::collectIds($this->fetchPage('&muted=1'));

        self::assertSame($this->collectEntryIds($copies), \array_slice($listed, 0, 2));
    }

    public function testAnEmptyFeedGroupListsAndCountsNothing(): void
    {
        $this->client->request('GET', '/api/entries?group=feeds', server: $this->headers);
        $listed = $this->payload($this->client);
        $this->client->request('GET', '/api/entries?group=feeds&muted=1', server: $this->headers);
        $muted = $this->payload($this->client);

        self::assertSame(['entries' => [], 'nextCursor' => null, 'mutedCount' => 0], $listed);
        self::assertSame(['entries' => [], 'nextCursor' => null], $muted);
    }

    #[DataProvider('exemptSurfaces')]
    public function testMutedIsRefusedOnExemptViews(string $parameters): void
    {
        $this->client->request('GET', '/api/entries?muted=1' . $parameters, server: $this->headers);

        $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('validation_error', $this->payload($this->client)['type']);
    }

    /** @return iterable<string, array{string}> */
    public static function exemptSurfaces(): iterable
    {
        yield 'favorites' => ['&view=favorites'];
        yield 'liked' => ['&view=liked'];
        yield 'for you' => ['&view=for-you'];
    }

    #[DataProvider('labelScopes')]
    public function testMutedIsRefusedOnALabelScope(string $parameters): void
    {
        $this->client->request('GET', '/api/entries?muted=1' . $parameters, server: $this->headers);

        $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('validation_error', $this->payload($this->client)['type']);
    }

    /** @return iterable<string, array{string}> */
    public static function labelScopes(): iterable
    {
        yield 'a label on the all view' => ['&label=3'];
        yield 'a label on the kept view' => ['&view=kept&label=unlabeled'];
    }

    #[DataProvider('viewsThatHideNoMutes')]
    public function testAViewThatHidesNoMutesCarriesNoMutedCount(string $view): void
    {
        self::assertArrayNotHasKey('mutedCount', $this->fetchPage('&view=' . $view));
    }

    /** @return iterable<string, array{string}> */
    public static function viewsThatHideNoMutes(): iterable
    {
        foreach (['favorites', 'kept', 'shared', 'liked'] as $view) {
            yield $view => [$view];
        }
    }

    public function testADeepLinkOpensAMutedEntry(): void
    {
        $this->client->request('GET', '/api/entries/' . $this->newestMuted->requireId(), server: $this->headers);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
    }

    public function testAMutedRowOnTheMutedPageIsCompleted(): void
    {
        $this->client->request(
            'POST',
            '/api/entries/complete',
            server: $this->jsonBearerFor($this->user),
            content: json_encode(['ids' => [$this->newestMuted->requireId()]], \JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame($this->collectEntryIds([$this->newestMuted]), self::collectIds($this->payload($this->client)));
    }

    public function testAMutedFavoriteIsCompleted(): void
    {
        $this->client->request(
            'POST',
            '/api/entries/complete',
            server: $this->jsonBearerFor($this->user),
            content: json_encode(['ids' => [$this->starredMuted->requireId()]], \JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $completed = self::collectIds($this->payload($this->client));
        self::assertSame($this->collectEntryIds([$this->starredMuted]), $completed);
    }

    /** @return array<mixed> */
    private function fetchPage(string $parameters): array
    {
        $this->client->request(
            'GET',
            '/api/entries?tag=' . $this->tag->requireId() . $parameters,
            server: $this->headers,
        );
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        return $this->payload($this->client);
    }

    private function subscribeTagged(Feed $feed, ?Tag $tag = null): Tag
    {
        $tag ??= new Tag($this->user, 'muted news');
        $this->entityManager->persist($tag);
        $subscription = new Subscription($this->user, $feed, new \DateTimeImmutable('2026-11-01 00:00:00'));
        $subscription->addTag($tag);
        $this->entityManager->persist($subscription);
        $this->entityManager->flush();

        return $tag;
    }

    private function persistDatedEntry(Feed $feed, string $title, string $publishedAt): Entry
    {
        $published = new \DateTimeImmutable($publishedAt);
        $entry = new Entry($feed, uniqid('guid-', true), null, $title, $published, $published);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function persistCopy(Feed $feed, string $publishedAt): Entry
    {
        $published = new \DateTimeImmutable($publishedAt);
        $url = 'https://news.example/one-story';
        $entry = new Entry($feed, uniqid('copy-', true), $url, 'One story', $published, $published, 'urlhash-one');
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<int>
     */
    private function collectEntryIds(array $entries): array
    {
        return array_map(static fn (Entry $entry): int => $entry->requireId(), $entries);
    }

    /**
     * @param array<mixed> $page
     *
     * @return list<mixed>
     */
    private static function collectIds(array $page): array
    {
        self::assertIsArray($page['entries']);

        return array_values(array_map(static function (mixed $entry): mixed {
            self::assertIsArray($entry);

            return $entry['id'];
        }, $page['entries']));
    }
}
