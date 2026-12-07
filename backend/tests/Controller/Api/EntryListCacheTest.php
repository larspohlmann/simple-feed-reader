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
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\PointsRedisAtAClosedPort;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class EntryListCacheTest extends ApiTestCase
{
    use PointsRedisAtAClosedPort;

    private int $subscriptionId;

    private int $tagId;

    protected function setUp(): void
    {
        parent::setUp();
        $url = (string) getenv('REDIS_URL');
        if ('' === $url) {
            return;
        }

        $connection = (new RedisConnectionFactory($url))->buildConnection();
        $keys = $connection->keys($this->prefix() . '*');
        if (\is_array($keys) && [] !== $keys) {
            $connection->del($keys);
        }
    }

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
        if ('' === (string) getenv('REDIS_URL')) {
            self::markTestSkipped('REDIS_URL is empty on this leg; the list cache runs against Docker.');
        }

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
        $fixtures->persistPost($tagged, 'tagged-newer', '2026-10-05T00:00:00Z');

        $home = $fixtures->subscribe($user, NetworkFeedSubscriptions::blueskyHome(1), SourceFormat::BLUESKY_API);
        $fixtures->persistPost($home, 'home-older', '2026-10-06T00:00:00Z');
        $fixtures->persistPost($home, 'home-newer', '2026-10-07T00:00:00Z');
        $this->entityManager()->flush();

        $this->subscriptionId = $tagged->requireId();
        $this->tagId = $tag->requireId();
    }

    private function hasStoredPage(User $user, EntryQuery $query): bool
    {
        $view = ListViewModel::fromQuery($query);
        self::assertNotNull($view);
        $connection = (new RedisConnectionFactory((string) getenv('REDIS_URL')))->buildConnection();
        $key = $this->prefix() . 'u:' . $user->requireId() . ':p:' . $view->pageKey($query->order);

        return 1 === $connection->exists($key);
    }

    private function pageJson(): EntryListPageJson
    {
        $pageJson = self::getContainer()->get(EntryListPageJson::class);
        self::assertInstanceOf(EntryListPageJson::class, $pageJson);

        return $pageJson;
    }

    private function prefix(): string
    {
        return 'list-cache-test' . (getenv('TEST_TOKEN') ?: '') . ':';
    }
}
