<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Entity\RecommendationItem;
use App\Entity\RecommendationRun;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchEntry;
use App\Entity\SavedSearchNetworkInclusion;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\YourStreamEntry;
use App\Enum\RecommendationEngineKind;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Enum\TrendingWindow;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Social\Mastodon\Support\MastodonTimelinePage;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\FeedOutcomePersisters;
use App\Tests\Support\ReadsEntryStates;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\StateMarks;
use App\Tests\Support\TrendingFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Response;

final class EntryControllerThreadTest extends ApiTestCase
{
    use ReadsEntryStates;

    private const string FEED_URL = 'social:mastodon:1:home';

    private KernelBrowser $client;

    private User $user;

    /** @var array<string, string> */
    private array $headers;

    private Subscription $subscription;

    private Entry $root;

    /** @var list<Entry> */
    private array $continuations;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->user = $this->factory()->create('thread-surfaces@example.com');
        $this->headers = $this->jsonBearerFor($this->user);
        $feed = new Feed(self::FEED_URL);
        $feed->setSourceFormat(SourceFormat::MASTODON_API);
        $this->entityManager()->persist($feed);
        $this->subscription = new Subscription($this->user, $feed, new \DateTimeImmutable('2026-10-01 00:00:00'));
        $this->entityManager()->persist($this->subscription);
        $this->entityManager()->flush();

        $clock = new MockClock('2026-10-10 17:00:00', 'UTC');
        FeedOutcomePersisters::fromContainer(self::getContainer(), $this->entityManager(), $clock)
            ->idle()
            ->storeTimeline($feed, MastodonTimelinePage::fromStatuses([
                self::buildStatus('102', 'Alpacatwo', '101'),
                self::buildStatus('101', 'Alpacaone', '100'),
                self::buildStatus('100', 'Walrusroot'),
            ]), $clock->now());
        $this->entityManager()->clear();
        $this->loadThread();
    }

    public function testTheListShowsTheRootWithItsThreadAndNoContinuation(): void
    {
        $page = $this->fetchPage('/api/entries?view=all');

        self::assertSame([$this->root->requireId()], self::collectIds($page));
        $listed = $page['entries'];
        self::assertIsArray($listed);
        self::assertIsArray($listed[0]);
        self::assertIsArray($listed[0]['thread']);
        self::assertCount(2, $listed[0]['thread']);
        self::assertSame(3, $listed[0]['threadLength']);
    }

    public function testTheUnreadCountsCountTheRootOnly(): void
    {
        $counts = $this->fetchPage('/api/subscriptions/counts');

        self::assertSame(
            [[
                'id' => $this->subscription->requireId(),
                'unreadCount' => 1,
                'entryCount' => 1,
                'newestEntryId' => $this->root->requireId(),
            ]],
            $counts['subscriptions'],
        );
        self::assertIsArray($counts['unreadTotals']);
        self::assertSame(1, $counts['unreadTotals']['allItems']);
    }

    public function testSearchFindsTheRootAndNeverAContinuation(): void
    {
        self::assertSame(
            [$this->root->requireId()],
            self::collectIds($this->fetchPage('/api/entries/search?q=walrusroot')),
        );
        self::assertSame([], self::collectIds($this->fetchPage('/api/entries/search?q=alpacaone')));
        self::assertSame([], self::collectIds($this->fetchPage('/api/entries/search?q=alpacatwo')));
    }

    public function testASavedSearchListsTheRootEvenWhenItsMatchesHoldContinuations(): void
    {
        $search = new SavedSearch($this->user, 'walrusroot', false);
        $this->entityManager()->persist($search);
        $this->entityManager()->persist(new SavedSearchNetworkInclusion($this->user, SocialNetwork::Mastodon));
        $this->entityManager()->flush();
        foreach ([$this->root, ...$this->continuations] as $entry) {
            $this->entityManager()->persist(
                new SavedSearchEntry($search, $entry, new \DateTimeImmutable('2026-10-10 17:00:00')),
            );
        }
        $this->entityManager()->flush();

        self::assertSame(
            [$this->root->requireId()],
            self::collectIds($this->fetchPage('/api/entries/saved-searches')),
        );
    }

    public function testYourStreamListsTheRootEvenWhenItsMatchesHoldContinuations(): void
    {
        foreach ([$this->root, ...$this->continuations] as $entry) {
            $this->entityManager()->persist(
                new YourStreamEntry($this->user, $entry, new \DateTimeImmutable('2026-10-10 17:00:00'), 1.0, 'stem'),
            );
        }
        $this->entityManager()->flush();

        self::assertSame([$this->root->requireId()], self::collectIds($this->fetchPage('/api/entries/your-stream')));
    }

    public function testForYouListsTheRootEvenWhenItsPicksHoldContinuations(): void
    {
        $run = new RecommendationRun($this->user, new \DateTimeImmutable('2026-10-10 17:00:00'));
        $run->snapshot(RecommendationEngineKind::Llm, [[1]]);
        $run->complete(new \DateTimeImmutable('2026-10-10 17:05:00'));
        $this->entityManager()->persist($run);
        foreach ([$this->root, ...$this->continuations] as $position => $entry) {
            $this->entityManager()->persist(new RecommendationItem($run, $entry, $position + 1, 'reason', 50));
        }
        $this->entityManager()->flush();

        self::assertSame([$this->root->requireId()], self::collectIds($this->fetchPage('/api/entries?view=for-you')));
    }

    public function testATrendingStoryListsTheSharingRootAndNeverAContinuation(): void
    {
        $fixtures = (new TrendingFixtures($this->entityManager()))->ownedBy($this->user);
        $annFeed = $fixtures->feed('ann', SocialNetwork::Bluesky);
        $other = $fixtures->linkShare($annFeed, '2031-05-14 09:00:00', self::buildCard());
        $another = $fixtures->linkShare(
            $fixtures->feed('ben', SocialNetwork::Bluesky),
            '2031-05-14 08:00:00',
            new LinkCardContent('https://other.example/walrus', 'Walrus elsewhere', null, null, 'Other'),
        );
        $this->entityManager()->flush();
        foreach ([$this->root, ...$this->continuations] as $post) {
            $this->entityManager()->persist(
                new LinkCard($post, 0, SharedLinks::of($this->entityManager(), self::buildCard())),
            );
        }
        $this->entityManager()->flush();
        $story = $fixtures->storyOfSites(TrendingWindow::Day, '2031-05-14 10:00:00', [
            [$other, 'outlet.example'],
            [$another, 'other.example'],
            [$this->root, 'outlet.example'],
            ...array_map(
                static fn (Entry $continuation): array => [$continuation, 'outlet.example'],
                $this->continuations,
            ),
        ]);
        $this->entityManager()->flush();

        $stories = $this->fetchPage('/api/trending?window=day')['stories'];
        self::assertIsArray($stories);
        self::assertIsArray($stories[0]);
        $shown = [];
        self::assertIsArray($stories[0]['articles']);
        foreach ($stories[0]['articles'] as $article) {
            self::assertIsArray($article);
            self::assertIsArray($article['shares']);
            $shown = [...$shown, $article['id'], ...array_column($article['shares'], 'id')];
        }
        $storyPage = $this->fetchPage(\sprintf('/api/entries/trending-stories/%d', $story->requireId()));

        self::assertContains($this->root->requireId(), $shown);
        $this->assertNoContinuationIn($shown);
        self::assertContains($this->root->requireId(), self::collectIds($storyPage));
        $this->assertNoContinuationIn(self::collectIds($storyPage));
    }

    public function testTheHistoryViewsHoldTheRootAndNoActedOnContinuation(): void
    {
        $actedOnAt = new \DateTimeImmutable('2026-10-10 18:00:00');
        foreach ([$this->root, ...$this->continuations] as $entry) {
            $state = StateMarks::markLiked(StateMarks::markFavorite(new EntryState($this->user, $entry)), $actedOnAt);
            $state->markViewed($actedOnAt);
            $this->entityManager()->persist($state);
        }
        $this->entityManager()->flush();

        foreach (['liked', 'favorites', 'viewed'] as $view) {
            $page = $this->fetchPage('/api/entries?view=' . $view);

            self::assertSame([$this->root->requireId()], self::collectIds($page), $view);
            self::assertIsArray($page['entries']);
            self::assertIsArray($page['entries'][0]);
            self::assertTrue($page['entries'][0]['isViewed'], $view);
        }
        $rootId = $this->root->requireId();
        $rootState = $this->fetchEntryStates($this->client, $this->headers, [$rootId])[$rootId];
        self::assertTrue($rootState['isLiked']);
        self::assertTrue($rootState['isFavorite']);
    }

    public function testAContinuationIdAnswersNotFound(): void
    {
        foreach ($this->continuations as $continuation) {
            $this->client->request('GET', '/api/entries/' . $continuation->requireId(), server: $this->headers);

            $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
        }
    }

    public function testUnsubscribingTheLastReaderLeavesNoEntryOfTheThread(): void
    {
        $this->client->request(
            'DELETE',
            '/api/subscriptions/' . $this->subscription->requireId(),
            server: $this->headers,
        );

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->entityManager()->clear();
        self::assertSame([], $this->entityManager()->getRepository(Entry::class)->findAll());
    }

    /** @param list<mixed> $ids */
    private function assertNoContinuationIn(array $ids): void
    {
        foreach ($this->continuations as $continuation) {
            self::assertNotContains($continuation->requireId(), $ids);
        }
    }

    private function loadThread(): void
    {
        $entries = $this->entityManager()->getRepository(Entry::class)->findAll();
        $roots = array_values(array_filter($entries, static fn (Entry $entry): bool => $entry->getParent() === null));
        self::assertCount(1, $roots);
        self::assertCount(3, $entries);
        $this->root = $roots[0];
        $this->continuations = array_values(array_filter(
            $entries,
            static fn (Entry $entry): bool => $entry->getParent() !== null,
        ));
        $this->subscription = $this->entityManager()->getRepository(Subscription::class)->findOneBy([])
            ?? throw new \LogicException('The seeded subscription is missing.');
        $this->user = $this->subscription->getUser();
    }

    /** @return array<mixed> */
    private function fetchPage(string $uri): array
    {
        $this->client->request('GET', $uri, server: $this->headers);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        return $this->payload($this->client);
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

    private static function buildCard(): LinkCardContent
    {
        return new LinkCardContent('https://outlet.example/walrus', 'Walrus story', null, null, 'Outlet');
    }

    private static function buildStatus(string $id, string $word, ?string $parentId = null): JsonNodeModel
    {
        return JsonNodeModel::fromValue([
            'id' => $id,
            'uri' => 'https://mastodon.example/users/bob/statuses/' . $id,
            'url' => 'https://mastodon.example/@bob/' . $id,
            'created_at' => \sprintf('2026-10-10T16:%02d:00.000Z', (int) $id - 100),
            'content' => '<p>' . $word . '</p>',
            'spoiler_text' => '',
            'in_reply_to_id' => $parentId,
            'in_reply_to_account_id' => $parentId === null ? null : '7',
            'account' => [
                'id' => '7',
                'acct' => 'bob',
                'display_name' => 'Bob',
                'url' => 'https://mastodon.example/@bob',
            ],
            'media_attachments' => [],
            'reblog' => null,
            'card' => null,
        ]);
    }
}
