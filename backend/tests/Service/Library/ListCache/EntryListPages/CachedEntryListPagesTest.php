<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache\EntryListPages;

use App\Enum\EntryView;
use App\Enum\ListCacheStore;
use App\Pagination\EntryCursor;
use App\Repository\EntryQuery;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Library\ListCache\CurrentListPages;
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
use App\Service\Library\ListCache\ReaderWrites;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\FakeEntryListPages;
use App\Tests\Support\ListCache\ListCacheTestPrefix;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\SeedsUsers;
use Psr\Cache\CacheItemInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class CachedEntryListPagesTest extends DbTestCase
{
    use SeedsUsers;
    use SwitchesListCache;

    private const string PAGE = '{"entries":[],"nextCursor":null}';
    private const string PAGE_WITH_ROWS_5_AND_6 = '{"entries":[{"id":5,"isHidden":false,"isViewed":false},'
        . '{"id":6,"isHidden":false,"isViewed":false}],"nextCursor":null}';
    private const string PAGE_WITH_ROW_5_HIDDEN = '{"entries":[{"id":5,"isHidden":true,"isViewed":false},'
        . '{"id":6,"isHidden":false,"isViewed":false}],"nextCursor":null}';

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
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
        $filesystem = new class () extends ArrayAdapter {
            public function save(CacheItemInterface $item): bool
            {
                return !str_starts_with($item->getKey(), ListCacheTestPrefix::build() . 'p.') && parent::save($item);
            }
        };
        $inner = new FakeEntryListPages();
        $pages = $this->buildPagesOnPool(
            $inner,
            $this->buildPool(static fn (): AdapterInterface => $filesystem),
        );
        $query = $this->buildUnreadQuery();

        $first = $pages->buildPage($query);
        $second = $pages->buildPage($query);

        self::assertTrue($filesystem->hasItem($this->keys()->formatOpensKey($this->userId)));
        self::assertSame(ListPageSource::DatabaseNotStored, $first->source);
        self::assertSame(FakeEntryListPages::formatPage($query), $first->json);
        self::assertSame(ListPageSource::DatabaseCacheOff, $second->source);
        self::assertCount(2, $inner->queries);
    }

    public function testAPageIsStampedWithTheLatestChangeReadBeforeTheBuild(): void
    {
        $this->userChanges()->recordReaderWide($this->userId);
        $stamp = $this->userChanges()->findLatestId($this->userId);
        $inner = new FakeEntryListPages();
        $inner->writeDuringBuild(function (EntryQuery $query): void {
            $this->userChanges()->recordReaderWide($query->userId);
        });
        $query = $this->buildUnreadQuery();

        $this->buildPages($inner)->buildPage($query);

        self::assertSame($stamp, $this->findStoredPage($query)?->stamp);
    }

    public function testAFillThatStartedBeforeAReaderWideWriteIsNotServed(): void
    {
        $inner = new FakeEntryListPages();
        $isWritten = false;
        $inner->writeDuringBuild(function (EntryQuery $query) use (&$isWritten): void {
            if (!$isWritten) {
                $isWritten = true;
                $this->userChanges()->recordReaderWide($query->userId);
            }
        });
        $pages = $this->buildPages($inner);
        $query = $this->buildUnreadQuery();
        $pages->buildPage($query);

        self::assertSame(ListPageSource::DatabaseCached, $pages->buildPage($query)->source);
        self::assertSame(ListPageSource::Cache, $pages->buildPage($query)->source);
        self::assertCount(2, $inner->queries);
    }

    public function testAFillThatStartedBeforeAReadStateWriteServesTheWrite(): void
    {
        $inner = new FakeEntryListPages();
        $inner->willBuild(self::PAGE_WITH_ROWS_5_AND_6);
        $inner->writeDuringBuild(function (EntryQuery $query): void {
            $this->recordEntryState($query->userId, new RecordedEntryStateModel(5, true, null));
        });
        $pages = $this->buildPages($inner);
        $query = $this->buildAllQuery();
        $pages->buildPage($query);

        $page = $pages->buildPage($query);

        self::assertSame(ListPageSource::CachePatched, $page->source);
        self::assertSame([5 => true, 6 => false], self::collectHiddenFlags($page->json));
        self::assertCount(1, $inner->queries);
    }

    public function testTwoOverlappingReadStateWritesAreBothServed(): void
    {
        $inner = new FakeEntryListPages();
        $inner->willBuild(self::PAGE_WITH_ROWS_5_AND_6);
        $pages = $this->buildPages($inner);
        $query = $this->buildAllQuery();
        $pages->buildPage($query);
        $this->recordEntryState($this->userId, new RecordedEntryStateModel(5, true, null));
        $this->recordEntryState($this->userId, new RecordedEntryStateModel(6, null, true));

        $page = $pages->buildPage($query);

        self::assertSame(ListPageSource::CachePatched, $page->source);
        self::assertSame([5 => true, 6 => false], self::collectHiddenFlags($page->json));
        self::assertSame([5 => false, 6 => true], self::collectViewedFlags($page->json));
        self::assertCount(1, $inner->queries);
    }

    public function testMarkingUnreadInTheUnreadViewIsAMiss(): void
    {
        $inner = new FakeEntryListPages();
        $inner->willBuild(self::PAGE_WITH_ROWS_5_AND_6);
        $pages = $this->buildPages($inner);
        $query = $this->buildUnreadQuery();
        $pages->buildPage($query);
        $this->recordEntryState($this->userId, new RecordedEntryStateModel(7, false, null));

        self::assertSame(ListPageSource::DatabaseCached, $pages->buildPage($query)->source);
        self::assertCount(2, $inner->queries);
    }

    public function testAnOldFillOverwritingANewerPageStillServesTheWrite(): void
    {
        $inner = new FakeEntryListPages();
        $inner->willBuild(self::PAGE_WITH_ROWS_5_AND_6);
        $query = $this->buildAllQuery();
        $pages = $this->buildPages($inner);
        $staleStamp = $this->userChanges()->findLatestId($this->userId);
        $isPaused = false;
        $inner->writeDuringBuild(function (EntryQuery $query) use ($inner, $pages, &$isPaused): void {
            if ($isPaused) {
                return;
            }
            $isPaused = true;
            $this->recordEntryState($query->userId, new RecordedEntryStateModel(5, true, null));
            $inner->willBuild(self::PAGE_WITH_ROW_5_HIDDEN);
            $pages->buildPage($query);
            $inner->willBuild(self::PAGE_WITH_ROWS_5_AND_6);
        });
        $pages->buildPage($query);
        self::assertSame($staleStamp, $this->findStoredPage($query)?->stamp);

        $page = $pages->buildPage($query);

        self::assertSame(ListPageSource::CachePatched, $page->source);
        self::assertSame([5 => true, 6 => false], self::collectHiddenFlags($page->json));
        self::assertCount(2, $inner->queries);
    }

    public function testAPatchedPageIsNotSavedBack(): void
    {
        $inner = new FakeEntryListPages();
        $inner->willBuild(self::PAGE_WITH_ROWS_5_AND_6);
        $pages = $this->buildPages($inner);
        $query = $this->buildAllQuery();
        $pages->buildPage($query);
        $stamp = $this->findStoredPage($query)?->stamp;
        $this->recordEntryState($this->userId, new RecordedEntryStateModel(5, true, null));

        self::assertSame(ListPageSource::CachePatched, $pages->buildPage($query)->source);

        $stored = $this->findStoredPage($query);
        self::assertSame(self::PAGE_WITH_ROWS_5_AND_6, $stored?->json);
        self::assertSame($stamp, $stored->stamp);
    }

    public function testAsManyReadStatesAsAWriteMayPatchServeThePagePatched(): void
    {
        $query = $this->warmAllPageWithReadStates(ReaderWrites::MAX_PATCHED_STATES);

        $page = $this->buildPages(new FakeEntryListPages())->buildPage($query);

        self::assertSame(ListPageSource::CachePatched, $page->source);
    }

    public function testOneReadStateMoreThanAWriteMayPatchIsAMiss(): void
    {
        $query = $this->warmAllPageWithReadStates(ReaderWrites::MAX_PATCHED_STATES + 1);

        $page = $this->buildPages(new FakeEntryListPages())->buildPage($query);

        self::assertSame(ListPageSource::DatabaseCached, $page->source);
    }

    public function testAReaderWideChangeAmongReadStatesIsAMiss(): void
    {
        $inner = new FakeEntryListPages();
        $inner->willBuild(self::PAGE_WITH_ROWS_5_AND_6);
        $pages = $this->buildPages($inner);
        $query = $this->buildAllQuery();
        $pages->buildPage($query);
        $this->recordEntryState($this->userId, new RecordedEntryStateModel(5, true, null));
        $this->userChanges()->recordReaderWide($this->userId);
        $this->recordEntryState($this->userId, new RecordedEntryStateModel(6, true, null));

        self::assertSame(ListPageSource::DatabaseCached, $pages->buildPage($query)->source);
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

    private function buildAllQuery(): EntryQuery
    {
        return new EntryQuery($this->userId, EntryView::All, limit: EntryQuery::MAX_LIMIT);
    }

    private function recordEntryState(int $userId, RecordedEntryStateModel $state): void
    {
        $this->userChanges()->recordEntryStates($userId, [$state]);
    }

    /** @return array<int, bool> */
    private static function collectHiddenFlags(string $json): array
    {
        return array_column(self::decodeRows($json), 'isHidden', 'id');
    }

    /** @return array<int, bool> */
    private static function collectViewedFlags(string $json): array
    {
        return array_column(self::decodeRows($json), 'isViewed', 'id');
    }

    /** @return list<array{id: int, isHidden: bool, isViewed: bool}> */
    private static function decodeRows(string $json): array
    {
        /** @var array{entries: list<array{id: int, isHidden: bool, isViewed: bool}>} $page */
        $page = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $page['entries'];
    }

    private function findStoredPage(EntryQuery $query): ?StoredListPageModel
    {
        $view = ListViewModel::fromQuery($query);
        self::assertNotNull($view);

        return $this->store()->findPage($query->userId, $view->formatPageKey($query->order));
    }

    private function warmAllPageWithReadStates(int $count): EntryQuery
    {
        $inner = new FakeEntryListPages();
        $inner->willBuild(self::PAGE_WITH_ROWS_5_AND_6);
        $query = $this->buildAllQuery();
        $this->buildPages($inner)->buildPage($query);
        $this->userChanges()->recordEntryStates($this->userId, array_map(
            static fn (int $entryId): RecordedEntryStateModel => new RecordedEntryStateModel($entryId, true, null),
            range(1, $count),
        ));

        return $query;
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
            $this->keys(),
            new ServiceLocator(['filesystem' => $filesystem]),
            new NullLogger(),
        );
    }

    private function buildPagesOnPool(EntryListPagesInterface $inner, ListCachePool $pool): CachedEntryListPages
    {
        $keys = $this->keys();
        $clock = new MockClock('2026-12-09T10:00:00Z');
        $store = new ListPageStore($pool, $keys);

        return new CachedEntryListPages(
            $inner,
            $store,
            new ListOpens($pool, $keys, $store, $clock),
            new ListCacheMarks($pool, $keys),
            new CurrentListPages($store, $this->userChanges()),
            new ListPageFiller($inner, $store, $this->userChanges(), $clock),
        );
    }

    private function keys(): ListCacheKeys
    {
        $keys = self::getContainer()->get(ListCacheKeys::class);
        self::assertInstanceOf(ListCacheKeys::class, $keys);

        return $keys;
    }
}
