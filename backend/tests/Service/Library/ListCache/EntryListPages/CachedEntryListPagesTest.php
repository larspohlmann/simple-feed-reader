<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache\EntryListPages;

use App\Enum\EntryView;
use App\Enum\ListCacheStore;
use App\Pagination\EntryCursor;
use App\Repository\EntryQuery;
use App\Service\Library\ListCache\EntryListPages\CachedEntryListPages;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;
use App\Service\Library\ListCache\ListCacheKeys;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListCachePool;
use App\Service\Library\ListCache\ListCacheStores;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageFiller;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Library\ListCache\Model\ListPageModel;
use App\Service\Library\ListCache\Model\ListPageSource;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Library\ListCache\Model\StoredListPageModel;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\FakeEntryListPages;
use App\Tests\Support\ListCache\ListCacheTestPrefix;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\SeedsUsers;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class CachedEntryListPagesTest extends DbTestCase
{
    use ReadsListCacheServices;
    use SeedsUsers;
    use SwitchesListCache;

    private const string PAGE = '{"entries":[],"nextCursor":null}';

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        self::switchToEmptyListCacheStore(ListCacheStore::Filesystem);
        $this->userId = $this->user('cached-pages@example.com')->requireId();
    }

    public function testSecondCallIsServedFromTheCache(): void
    {
        $inner = $this->createMock(EntryListPagesInterface::class);
        $inner->expects($this->once())->method('buildPage')->willReturn(self::buildPlainPage());
        $pages = $this->buildPages($inner);
        $query = $this->buildUnreadQuery();

        $first = $pages->buildPage($query);

        self::assertSame($first->json, $pages->buildPage($query)->json);
    }

    public function testAHitReportsCacheWithItsTimes(): void
    {
        $pages = $this->buildPages(new FakeEntryListPages());
        $query = $this->buildUnreadQuery();
        $pages->buildPage($query);

        $page = $pages->buildPage($query);

        self::assertSame(ListPageSource::Cache, $page->source);
        self::assertSame(FakeEntryListPages::formatPage($query), $page->json);
        self::assertEquals($this->findStoredPage($query)?->toTimes(), $page->times);
    }

    public function testAStoredMissReportsDatabaseCached(): void
    {
        $pages = $this->buildPages(new FakeEntryListPages());
        $query = $this->buildUnreadQuery();

        $page = $pages->buildPage($query);

        self::assertSame(ListPageSource::DatabaseCached, $page->source);
        self::assertSame(FakeEntryListPages::formatPage($query), $page->json);
        self::assertEquals($this->findStoredPage($query)?->toTimes(), $page->times);
    }

    public function testAnUncacheableQueryReportsDatabaseUncached(): void
    {
        $pages = $this->buildPages(new FakeEntryListPages());
        $query = new EntryQuery(
            $this->userId,
            cursor: new EntryCursor(new \DateTimeImmutable('2026-12-01T00:00:00Z'), 5),
            limit: EntryQuery::MAX_LIMIT,
        );

        $page = $pages->buildPage($query);

        self::assertSame(ListPageSource::DatabaseUncached, $page->source);
        self::assertSame(FakeEntryListPages::formatPage($query), $page->json);
        self::assertNull($page->times);
    }

    public function testASwitchedOffCacheReportsDatabaseCacheOff(): void
    {
        $pages = $this->buildPages(new FakeEntryListPages());
        self::storeListCacheStore(ListCacheStore::Off);
        $query = $this->buildUnreadQuery();

        $page = $pages->buildPage($query);

        self::assertSame(ListPageSource::DatabaseCacheOff, $page->source);
        self::assertSame(FakeEntryListPages::formatPage($query), $page->json);
        self::assertNull($page->times);
    }

    public function testUncacheableQueriesNeverTouchThePool(): void
    {
        $queries = [
            new EntryQuery(
                $this->userId,
                cursor: new EntryCursor(new \DateTimeImmutable('2026-12-01T00:00:00Z'), 5),
                limit: EntryQuery::MAX_LIMIT,
            ),
            new EntryQuery($this->userId, limit: EntryQuery::DEFAULT_LIMIT),
            new EntryQuery($this->userId, EntryView::Favorites, limit: EntryQuery::MAX_LIMIT),
            new EntryQuery($this->userId, limit: EntryQuery::MAX_LIMIT)->withMutedOnly(),
        ];
        $inner = $this->createMock(EntryListPagesInterface::class);
        $inner->expects($this->exactly(2 * \count($queries)))->method('buildPage')->willReturn(self::buildPlainPage());
        $poolBuilds = 0;
        $pages = $this->buildPagesOnPool($inner, $this->buildPool(
            static function () use (&$poolBuilds): AdapterInterface {
                ++$poolBuilds;

                return self::createStub(AdapterInterface::class);
            },
        ));

        foreach ($queries as $query) {
            $pages->buildPage($query);
            $pages->buildPage($query);
        }

        self::assertSame(0, $poolBuilds);
    }

    public function testFirstOpenMarksUserDirty(): void
    {
        $inner = $this->createStub(EntryListPagesInterface::class);
        $inner->method('buildPage')->willReturn(self::buildPlainPage());
        $pages = $this->buildPages($inner);
        $query = new EntryQuery($this->userId, EntryView::All, tagId: 3, limit: EntryQuery::MAX_LIMIT);

        $pages->buildPage($query);
        self::assertSame([$this->userId], $this->marks()->takeDirtyUsers());

        $pages->buildPage($query);
        self::assertSame([], $this->marks()->takeDirtyUsers());
    }

    public function testAFailedSaveMarksTheStoreDownAndStillServesThePage(): void
    {
        $filesystem = self::createStub(AdapterInterface::class);
        $filesystem->method('getItem')->willReturnCallback(static fn (): CacheItem => new CacheItem());
        $filesystem->method('save')->willReturn(false);
        $inner = new FakeEntryListPages();
        $pages = $this->buildPagesOnPool(
            $inner,
            $this->buildPool(static fn (): AdapterInterface => $filesystem),
        );
        $query = $this->buildUnreadQuery();

        $first = $pages->buildPage($query);
        $second = $pages->buildPage($query);

        self::assertSame(ListPageSource::DatabaseNotStored, $first->source);
        self::assertSame(FakeEntryListPages::formatPage($query), $first->json);
        self::assertSame(ListPageSource::DatabaseCacheOff, $second->source);
        self::assertCount(2, $inner->queries);
    }

    public function testAPageIsStampedWithTheLatestChangeReadBeforeTheBuild(): void
    {
        $this->userChanges()->recordUnclassified($this->userId);
        $stamp = $this->userChanges()->findLatestId($this->userId);
        $inner = new FakeEntryListPages();
        $inner->writeDuringBuild(function (EntryQuery $query): void {
            $this->userChanges()->recordUnclassified($query->userId);
        });
        $query = $this->buildUnreadQuery();

        $this->buildPages($inner)->buildPage($query);

        self::assertSame($stamp, $this->findStoredPage($query)?->stamp);
    }

    public function testAFillThatStartedBeforeAnUnclassifiedWriteIsNotServed(): void
    {
        $inner = new FakeEntryListPages();
        $isWritten = false;
        $inner->writeDuringBuild(function (EntryQuery $query) use (&$isWritten): void {
            if (!$isWritten) {
                $isWritten = true;
                $this->userChanges()->recordUnclassified($query->userId);
            }
        });
        $pages = $this->buildPages($inner);
        $query = $this->buildUnreadQuery();
        $pages->buildPage($query);

        self::assertSame(ListPageSource::DatabaseCached, $pages->buildPage($query)->source);
        self::assertSame(ListPageSource::Cache, $pages->buildPage($query)->source);
        self::assertCount(2, $inner->queries);
    }

    private static function buildPlainPage(): ListPageModel
    {
        return new ListPageModel(self::PAGE, ListPageSource::DatabaseCacheOff);
    }

    private function buildUnreadQuery(): EntryQuery
    {
        return new EntryQuery($this->userId, EntryView::Unread, limit: EntryQuery::MAX_LIMIT);
    }

    private function findStoredPage(EntryQuery $query): ?StoredListPageModel
    {
        $view = ListViewModel::fromQuery($query);
        self::assertNotNull($view);

        return $this->store()->findPage($query->userId, $view->formatPageKey($query->order));
    }

    private function buildPages(EntryListPagesInterface $inner): CachedEntryListPages
    {
        return $this->buildPagesOnPool($inner, $this->pool());
    }

    /**
     * @param \Closure(): AdapterInterface $filesystem
     */
    private function buildPool(\Closure $filesystem): ListCachePool
    {
        $stores = self::getContainer()->get(ListCacheStores::class);
        self::assertInstanceOf(ListCacheStores::class, $stores);

        return new ListCachePool(
            $stores,
            new RedisConnectionFactory(''),
            new ServiceLocator(['filesystem' => $filesystem]),
            new NullLogger(),
            ListCacheTestPrefix::build(),
        );
    }

    private function buildPagesOnPool(EntryListPagesInterface $inner, ListCachePool $pool): CachedEntryListPages
    {
        $keys = self::getContainer()->get(ListCacheKeys::class);
        self::assertInstanceOf(ListCacheKeys::class, $keys);
        $clock = new MockClock('2026-12-09T10:00:00Z');
        $store = new ListPageStore($pool, $keys);

        return new CachedEntryListPages(
            $inner,
            $store,
            new ListOpens($pool, $keys, $store, $clock),
            new ListCacheMarks($pool, $keys),
            $this->userChanges(),
            new ListPageFiller($inner, $store, $this->userChanges(), $clock),
        );
    }
}
