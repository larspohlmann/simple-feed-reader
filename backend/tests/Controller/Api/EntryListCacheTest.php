<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Tag;
use App\Entity\User;
use App\Enum\EntryView;
use App\Enum\FeedGroup;
use App\Enum\ListOrder;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Http\EntryListPageJson;
use App\Repository\EntryQuery;
use App\Repository\NetworkScope;
use App\Service\Library\ListCache\EntryListPages\CachedEntryListPages;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\ListCache\CountingEntryListPages;
use App\Tests\Support\ListCache\ListCacheTestPrefix;
use App\Tests\Support\ListCache\RequiresListCacheRedis;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\PointsRedisAtAClosedPort;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class EntryListCacheTest extends ApiTestCase
{
    use PointsRedisAtAClosedPort;
    use RequiresListCacheRedis;
    use SwitchesListCache;

    private const string LIST_URL = '/api/entries?limit=100&';
    private const string UNREAD_LIST = 'view=unread&order=desc';

    /** @var array<string, array{EntryView, ListOrder}> */
    private const array MAIN_LISTS = [
        'view=unread&order=desc' => [EntryView::Unread, ListOrder::NewestFirst],
        'view=unread&order=asc' => [EntryView::Unread, ListOrder::OldestFirst],
        'view=all&order=desc' => [EntryView::All, ListOrder::NewestFirst],
        'view=all&order=asc' => [EntryView::All, ListOrder::OldestFirst],
    ];

    private int $subscriptionId;

    private int $tagId;

    private int $taggedEntryId;

    private int $homeEntryId;

    protected function tearDown(): void
    {
        $this->restoreRedisUrl();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, \Closure(self, int): EntryQuery}>
     */
    public static function cacheableLists(): iterable
    {
        yield 'unread' => ['view=unread', static fn (self $test, int $userId): EntryQuery => new EntryQuery(
            $userId,
            EntryView::Unread,
            limit: EntryQuery::MAX_LIMIT,
        )];
        yield 'all, oldest first' => [
            'view=all&order=asc',
            static fn (self $test, int $userId): EntryQuery => new EntryQuery(
                $userId,
                limit: EntryQuery::MAX_LIMIT,
                order: ListOrder::OldestFirst,
            ),
        ];
        yield 'subscription' => [
            'subscription={subscription}',
            static fn (self $test, int $userId): EntryQuery => new EntryQuery(
                $userId,
                subscriptionId: $test->subscriptionId,
                limit: EntryQuery::MAX_LIMIT,
            ),
        ];
        yield 'tag, unread' => [
            'view=unread&tag={tag}',
            static fn (self $test, int $userId): EntryQuery => new EntryQuery(
                $userId,
                EntryView::Unread,
                tagId: $test->tagId,
                limit: EntryQuery::MAX_LIMIT,
            ),
        ];
        yield 'group' => ['group=tags', static fn (self $test, int $userId): EntryQuery => new EntryQuery(
            $userId,
            limit: EntryQuery::MAX_LIMIT,
            feedGroup: FeedGroup::Tags,
        )];
        yield 'network, oldest first' => [
            'network=bluesky&order=asc',
            static fn (self $test, int $userId): EntryQuery => new EntryQuery(
                $userId,
                limit: EntryQuery::MAX_LIMIT,
                order: ListOrder::OldestFirst,
                networkScope: NetworkScope::whole(SocialNetwork::Bluesky),
            ),
        ];
    }

    /**
     * @param \Closure(self, int): EntryQuery $buildQuery
     */
    #[DataProvider('cacheableLists')]
    public function testCachedPageEqualsDbPage(string $parameters, \Closure $buildQuery): void
    {
        self::requireRedisUrl();

        $client = self::createClient();
        $user = $this->signIn($client, 'cached-list@example.com');
        $this->seedLists($user);
        $query = $buildQuery($this, $user->requireId());
        $url = '/api/entries?limit=100&' . strtr($parameters, [
            '{subscription}' => (string) $this->subscriptionId,
            '{tag}' => (string) $this->tagId,
        ]);

        $first = $this->fetchList($client, $url);
        $second = $this->fetchList($client, $url);

        self::assertSame($first, $second);
        self::assertSame($this->pageJson()->buildPageJson($query), $second);
        self::assertNotSame('{"entries":[],"nextCursor":null}', $second);
        self::assertTrue($this->hasStoredPage($user, $query));
    }

    public function testListFallsBackToDbWhenRedisIsUnreachable(): void
    {
        $this->pointRedisAtAClosedPort();
        $client = self::createClient();
        $user = $this->signIn($client, 'unreachable-cache@example.com');
        $this->seedLists($user);

        $page = $this->fetchList($client, '/api/entries?view=unread&limit=100');

        self::assertInstanceOf(CachedEntryListPages::class, self::getContainer()->get(EntryListPagesInterface::class));
        self::assertSame(
            $this->pageJson()->buildPageJson(
                new EntryQuery($user->requireId(), EntryView::Unread, limit: EntryQuery::MAX_LIMIT),
            ),
            $page,
        );
    }

    public function testMarkReadPatchesInPlace(): void
    {
        [$client, $user] = $this->warmMainLists('mark-read-cache@example.com');

        $this->patchState($client, $this->taggedEntryId, ['isHidden' => true]);

        $pages = $this->assertRefetchedPagesMatchDb($client, $user, self::expectBuildsOnEveryList(0));
        self::assertStringNotContainsString('"id":' . $this->taggedEntryId . ',', $pages['view=unread&order=desc']);
        self::assertStringContainsString('"id":' . $this->taggedEntryId . ',', $pages['view=all&order=desc']);
    }

    public function testMarkUnreadEvictsUnreadPages(): void
    {
        self::requireRedisUrl();
        $client = self::createClient();
        $user = $this->signIn($client, 'mark-unread-cache@example.com');
        $this->seedLists($user);
        $this->patchState($client, $this->taggedEntryId, ['isHidden' => true]);
        $this->fetchMainLists($client);

        $this->patchState($client, $this->taggedEntryId, ['isHidden' => false]);

        $this->assertRefetchedPagesMatchDb($client, $user, [
            'view=unread&order=desc' => 1,
            'view=unread&order=asc' => 1,
            'view=all&order=desc' => 0,
            'view=all&order=asc' => 0,
        ]);
    }

    public function testOpenMarksViewed(): void
    {
        [$client, $user] = $this->warmMainLists('open-cache@example.com');

        $this->patchState($client, $this->taggedEntryId, ['isViewed' => true]);

        $this->assertRefetchedPagesMatchDb($client, $user, self::expectBuildsOnEveryList(0));
    }

    public function testBatchMarkReadPatches(): void
    {
        [$client, $user] = $this->warmMainLists('batch-cache@example.com');

        $this->sendJson($client, 'POST', '/api/entries/mark-read-batch', [
            'ids' => [$this->taggedEntryId, $this->homeEntryId],
        ]);

        $this->assertRefetchedPagesMatchDb($client, $user, self::expectBuildsOnEveryList(0));
    }

    public function testStarEvicts(): void
    {
        [$client, $user] = $this->warmMainLists('star-cache@example.com');

        $this->patchState($client, $this->taggedEntryId, ['isFavorite' => true]);

        $this->assertRefetchedPagesMatchDb($client, $user, self::expectBuildsOnEveryList(1));
    }

    public function testMarkAllReadEvicts(): void
    {
        [$client, $user] = $this->warmMainLists('mark-all-cache@example.com');

        $this->sendJson($client, 'POST', '/api/entries/mark-read', [
            'scope' => 'all',
            'until' => '2026-12-01T00:00:00Z',
        ]);

        $this->assertRefetchedPagesMatchDb($client, $user, self::expectBuildsOnEveryList(1));
    }

    public function testMuteTermEvicts(): void
    {
        [$client, $user] = $this->warmMainLists('mute-cache@example.com');

        $this->sendJson($client, 'POST', '/api/me/muted-terms', ['kind' => 'words', 'term' => 'tagged']);

        $this->assertRefetchedPagesMatchDb($client, $user, self::expectBuildsOnEveryList(1));
    }

    public function testUnsubscribeEvicts(): void
    {
        [$client, $user] = $this->warmMainLists('unsubscribe-cache@example.com');

        $client->request('DELETE', '/api/subscriptions/' . $this->subscriptionId);
        self::assertResponseIsSuccessful();

        $this->assertRefetchedPagesMatchDb($client, $user, self::expectBuildsOnEveryList(1));
    }

    public function testSubscriptionRenameEvicts(): void
    {
        [$client, $user] = $this->warmMainLists('rename-cache@example.com');

        $this->sendJson($client, 'PATCH', '/api/subscriptions/' . $this->subscriptionId, [
            'customTitle' => 'Renamed feed',
        ]);

        $pages = $this->assertRefetchedPagesMatchDb($client, $user, self::expectBuildsOnEveryList(1));
        self::assertStringContainsString('Renamed feed', $pages['view=all&order=desc']);
    }

    public function testOffServesTheDatabasePageWithoutTouchingRedis(): void
    {
        [$client, $user] = $this->seedSwitchedOff('off-cache@example.com');

        $first = $this->fetchList($client, self::LIST_URL . self::UNREAD_LIST);
        $second = $this->fetchList($client, self::LIST_URL . self::UNREAD_LIST);

        $databasePage = $this->pageJson()->buildPageJson(self::buildUnreadQuery($user));
        self::assertSame($databasePage, $first);
        self::assertSame($databasePage, $second);
        self::assertSame([], $this->findUserKeys($user));
        self::assertSame([], $this->opens()->findOpenedViewKeys($user->requireId()));
    }

    public function testAPageFilledWhileOffIsNeverServed(): void
    {
        [$client, $user] = $this->seedSwitchedOff('filled-while-off@example.com');
        $query = self::buildUnreadQuery($user);
        $view = ListViewModel::fromQuery($query);
        self::assertNotNull($view);
        $store = $this->store();
        self::assertTrue($store->savePageIfGeneration(
            $user->requireId(),
            $view->formatPageKey($query->order),
            '{"entries":[],"nextCursor":"doctored"}',
            $store->readGeneration($user->requireId()),
        ));

        $page = $this->fetchList($client, self::LIST_URL . self::UNREAD_LIST);

        self::assertSame($this->pageJson()->buildPageJson($query), $page);
    }

    public function testTurningItBackOnStartsCold(): void
    {
        [$client, $user] = $this->seedSwitchedOff('back-on-cache@example.com');
        $this->fetchList($client, self::LIST_URL . self::UNREAD_LIST);

        self::storeListCacheEnabled(true);

        $this->fetchList($client, self::LIST_URL . self::UNREAD_LIST);
        self::assertSame(1, $this->countingBuilds()->builds);
        self::assertTrue($this->hasStoredPage($user, self::buildUnreadQuery($user)));
        $this->fetchList($client, self::LIST_URL . self::UNREAD_LIST);
        self::assertSame(0, $this->countingBuilds()->builds);
    }

    /**
     * @return array{KernelBrowser, User}
     */
    private function warmMainLists(string $email): array
    {
        $client = self::createClient();
        $user = $this->signIn($client, $email);
        $this->seedLists($user);
        $this->fetchMainLists($client);

        return [$client, $user];
    }

    /**
     * @return array<string, int>
     */
    private static function expectBuildsOnEveryList(int $builds): array
    {
        return array_fill_keys(array_keys(self::MAIN_LISTS), $builds);
    }

    private function fetchMainLists(KernelBrowser $client): void
    {
        self::requireRedisUrl();

        foreach (array_keys(self::MAIN_LISTS) as $parameters) {
            $this->fetchList($client, self::LIST_URL . $parameters);
            self::assertSame(1, $this->countingBuilds()->builds, $parameters . ' was not built on its first fetch');
        }
    }

    /**
     * @param array<string, int> $expectedBuilds the DB builds each refetch may take, by list parameters
     *
     * @return array<string, string> the refetched pages, by list parameters
     */
    private function assertRefetchedPagesMatchDb(KernelBrowser $client, User $user, array $expectedBuilds): array
    {
        $pages = [];
        foreach (self::MAIN_LISTS as $parameters => [$view, $order]) {
            $pages[$parameters] = $this->fetchList($client, self::LIST_URL . $parameters);
            self::assertSame($expectedBuilds[$parameters], $this->countingBuilds()->builds, $parameters);
            self::assertSame(
                $this->pageJson()->buildPageJson(
                    new EntryQuery($user->requireId(), $view, limit: EntryQuery::MAX_LIMIT, order: $order),
                ),
                $pages[$parameters],
                $parameters,
            );
        }

        return $pages;
    }

    /**
     * @param array<string, bool> $change
     */
    private function patchState(KernelBrowser $client, int $entryId, array $change): void
    {
        $this->sendJson($client, 'PATCH', '/api/entries/' . $entryId . '/state', $change);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function sendJson(KernelBrowser $client, string $method, string $url, array $body): void
    {
        $client->request(
            $method,
            $url,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($body, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
    }

    private function countingBuilds(): CountingEntryListPages
    {
        $builds = self::getContainer()->get(CountingEntryListPages::class);
        self::assertInstanceOf(CountingEntryListPages::class, $builds);

        return $builds;
    }

    private function fetchList(KernelBrowser $client, string $url): string
    {
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/json');

        return (string) $client->getResponse()->getContent();
    }

    private function seedLists(User $user): void
    {
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $tag = new Tag($user, 'news');
        $this->entityManager()->persist($tag);

        $tagged = $fixtures->subscribe($user, 'https://example.com/tagged.xml');
        $tagged->addTag($tag);
        $fixtures->persistPost($tagged, 'tagged-older', '2026-10-04T00:00:00Z');
        $taggedEntry = $fixtures->persistPost($tagged, 'tagged-newer', '2026-10-05T00:00:00Z');

        $home = $fixtures->subscribe($user, NetworkFeedSubscriptions::blueskyHome(1), SourceFormat::BLUESKY_API);
        $fixtures->persistPost($home, 'home-older', '2026-10-06T00:00:00Z');
        $homeEntry = $fixtures->persistPost($home, 'home-newer', '2026-10-07T00:00:00Z');
        $this->entityManager()->flush();

        $this->subscriptionId = $tagged->requireId();
        $this->tagId = $tag->requireId();
        $this->taggedEntryId = $taggedEntry->requireId();
        $this->homeEntryId = $homeEntry->requireId();
    }

    /**
     * @return array{KernelBrowser, User}
     */
    private function seedSwitchedOff(string $email): array
    {
        self::requireRedisUrl();
        $client = self::createClient();
        $user = $this->signIn($client, $email);
        $this->seedLists($user);
        self::storeListCacheEnabled(false);

        return [$client, $user];
    }

    private static function buildUnreadQuery(User $user): EntryQuery
    {
        return new EntryQuery($user->requireId(), EntryView::Unread, limit: EntryQuery::MAX_LIMIT);
    }

    /**
     * @return list<string>
     */
    private function findUserKeys(User $user): array
    {
        $redis = new RedisConnectionFactory(self::requireRedisUrl())->buildConnection();
        $keys = $redis->keys(ListCacheTestPrefix::build() . '*');
        $userKey = '/(^|:)u:' . $user->requireId() . ':/';

        return array_values(array_filter(
            \is_array($keys) ? $keys : [],
            static fn (string $key): bool => preg_match($userKey, $key) === 1,
        ));
    }

    private function opens(): ListOpens
    {
        $opens = self::getContainer()->get(ListOpens::class);
        self::assertInstanceOf(ListOpens::class, $opens);

        return $opens;
    }

    private function store(): ListPageStore
    {
        $store = self::getContainer()->get(ListPageStore::class);
        self::assertInstanceOf(ListPageStore::class, $store);

        return $store;
    }

    private function hasStoredPage(User $user, EntryQuery $query): bool
    {
        $view = ListViewModel::fromQuery($query);
        self::assertNotNull($view);

        return $this->store()->findPage($user->requireId(), $view->formatPageKey($query->order)) !== null;
    }

    private function pageJson(): EntryListPageJson
    {
        $pageJson = self::getContainer()->get(EntryListPageJson::class);
        self::assertInstanceOf(EntryListPageJson::class, $pageJson);

        return $pageJson;
    }
}
