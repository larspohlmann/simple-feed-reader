<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache\EntryListPages;

use App\Enum\EntryView;
use App\Enum\ListCacheStore;
use App\Enum\ListOrder;
use App\Pagination\EntryCursor;
use App\Repository\EntryQuery;
use App\Service\Library\ListCache\EntryListPages\CachedEntryListPages;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;
use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Library\ListCache\Model\ListPageModel;
use App\Service\Library\ListCache\Model\ListPageSource;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Tests\Service\Library\ListCache\RedisListCacheTestCase;
use App\Tests\Support\ListCache\FakeEntryListPages;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class CachedEntryListPagesTest extends RedisListCacheTestCase
{
    private const int USER_ID = 7;
    private const string PAGE = '{"entries":[],"nextCursor":null}';
    private const string UNREACHABLE_REDIS_URL = 'redis://127.0.0.1:1';

    private ListCacheMarks $marks;

    private ListPageStore $store;

    public function testSecondCallIsServedFromRedis(): void
    {
        $inner = $this->createMock(EntryListPagesInterface::class);
        $inner->expects($this->once())->method('buildPage')->willReturn(self::buildPlainPage());
        $pages = $this->requirePages($inner);
        $query = new EntryQuery(self::USER_ID, EntryView::Unread, limit: EntryQuery::MAX_LIMIT);

        $first = $pages->buildPage($query);

        self::assertSame($first->json, $pages->buildPage($query)->json);
    }

    public function testAHitReportsCacheWithItsPageKey(): void
    {
        $pages = $this->requirePages(new FakeEntryListPages());
        $query = new EntryQuery(self::USER_ID, EntryView::Unread, limit: EntryQuery::MAX_LIMIT);
        $pages->buildPage($query);

        $page = $pages->buildPage($query);

        self::assertSame(ListPageSource::Cache, $page->source);
        self::assertSame(FakeEntryListPages::formatPage($query), $page->json);
        self::assertSame(
            ListViewModel::fromQuery($query)?->formatPageKey(ListOrder::NewestFirst),
            $page->pageKey,
        );
    }

    public function testAStoredMissReportsDatabaseCached(): void
    {
        $pages = $this->requirePages(new FakeEntryListPages());
        $query = new EntryQuery(self::USER_ID, EntryView::Unread, limit: EntryQuery::MAX_LIMIT);

        $page = $pages->buildPage($query);

        self::assertSame(ListPageSource::DatabaseCached, $page->source);
        self::assertSame(FakeEntryListPages::formatPage($query), $page->json);
        self::assertNull($page->pageKey);
    }

    public function testAMissWhoseSaveLostTheRaceReportsDatabaseNotStored(): void
    {
        $inner = new FakeEntryListPages();
        $pages = $this->requirePages($inner);
        $inner->writeDuringBuild(function (EntryQuery $query): void {
            $this->store->advanceGeneration($query->userId);
        });
        $query = new EntryQuery(self::USER_ID, EntryView::Unread, limit: EntryQuery::MAX_LIMIT);

        $page = $pages->buildPage($query);

        self::assertSame(ListPageSource::DatabaseNotStored, $page->source);
        self::assertSame(FakeEntryListPages::formatPage($query), $page->json);
        self::assertNull($page->pageKey);
    }

    public function testAnUncacheableQueryReportsDatabaseUncached(): void
    {
        $pages = $this->requirePages(new FakeEntryListPages());
        $query = new EntryQuery(
            self::USER_ID,
            cursor: new EntryCursor(new \DateTimeImmutable('2026-12-01T00:00:00Z'), 5),
            limit: EntryQuery::MAX_LIMIT,
        );

        $page = $pages->buildPage($query);

        self::assertSame(ListPageSource::DatabaseUncached, $page->source);
        self::assertSame(FakeEntryListPages::formatPage($query), $page->json);
        self::assertNull($page->pageKey);
    }

    public function testASwitchedOffCacheReportsDatabaseCacheOff(): void
    {
        $pages = $this->requirePages(new FakeEntryListPages());
        self::storeListCacheStore(ListCacheStore::Off);
        $query = new EntryQuery(self::USER_ID, EntryView::Unread, limit: EntryQuery::MAX_LIMIT);

        $page = $pages->buildPage($query);

        self::assertSame(ListPageSource::DatabaseCacheOff, $page->source);
        self::assertSame(FakeEntryListPages::formatPage($query), $page->json);
    }

    public function testRedisFailingDuringTheRequestReportsDatabaseCacheOff(): void
    {
        $connection = new ListCacheConnection(
            new RedisConnectionFactory(self::UNREACHABLE_REDIS_URL),
            new NullLogger(),
            $this->prefix(),
            'release',
        );
        $store = self::buildListPageStore($connection, self::UNREACHABLE_REDIS_URL);
        $pages = new CachedEntryListPages(
            new FakeEntryListPages(),
            $store,
            new ListOpens($connection, $store, new MockClock(self::CLOCK_START)),
            new ListCacheMarks($connection),
        );
        $query = new EntryQuery(self::USER_ID, EntryView::Unread, limit: EntryQuery::MAX_LIMIT);
        self::assertTrue($store->isAvailable());

        $page = $pages->buildPage($query);

        self::assertSame(ListPageSource::DatabaseCacheOff, $page->source);
        self::assertSame(FakeEntryListPages::formatPage($query), $page->json);
    }

    public function testUncacheableQueriesNeverTouchRedis(): void
    {
        $queries = [
            new EntryQuery(
                self::USER_ID,
                cursor: new EntryCursor(new \DateTimeImmutable('2026-12-01T00:00:00Z'), 5),
                limit: EntryQuery::MAX_LIMIT,
            ),
            new EntryQuery(self::USER_ID, limit: EntryQuery::DEFAULT_LIMIT),
            new EntryQuery(self::USER_ID, EntryView::Favorites, limit: EntryQuery::MAX_LIMIT),
            new EntryQuery(self::USER_ID, limit: EntryQuery::MAX_LIMIT)->withMutedOnly(),
        ];
        $inner = $this->createMock(EntryListPagesInterface::class);
        $inner->expects($this->exactly(2 * \count($queries)))->method('buildPage')->willReturn(self::buildPlainPage());
        $pages = $this->requirePages($inner);

        foreach ($queries as $query) {
            $pages->buildPage($query);
            $pages->buildPage($query);
        }

        self::assertSame([], $this->readStoredKeys());
    }

    public function testFirstOpenMarksUserDirty(): void
    {
        $inner = $this->createStub(EntryListPagesInterface::class);
        $inner->method('buildPage')->willReturn(self::buildPlainPage());
        $pages = $this->requirePages($inner);
        $query = new EntryQuery(self::USER_ID, EntryView::All, tagId: 3, limit: EntryQuery::MAX_LIMIT);

        $pages->buildPage($query);
        self::assertSame([self::USER_ID], $this->marks->takeDirtyUsers(10));

        $pages->buildPage($query);
        self::assertSame([], $this->marks->takeDirtyUsers(10));
    }

    private static function buildPlainPage(): ListPageModel
    {
        return new ListPageModel(self::PAGE, ListPageSource::DatabaseCacheOff);
    }

    private function requirePages(EntryListPagesInterface $inner): CachedEntryListPages
    {
        $this->store = $this->buildStore();
        $this->marks = $this->buildMarks();

        return new CachedEntryListPages(
            $inner,
            $this->store,
            $this->buildOpens($this->store),
            $this->marks,
        );
    }

    /** @return list<string> */
    private function readStoredKeys(): array
    {
        $connection = (new RedisConnectionFactory((string) getenv('REDIS_URL')))->buildConnection();
        $keys = $connection->keys($this->prefix() . '*');

        return \is_array($keys) ? array_values(array_filter($keys, \is_string(...))) : [];
    }
}
