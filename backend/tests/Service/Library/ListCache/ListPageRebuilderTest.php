<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Enum\EntryView;
use App\Enum\ListCacheStore;
use App\Enum\ListOrder;
use App\Repository\EntryQuery;
use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListCacheStores;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageRebuilder;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Tests\Support\ListCache\FakeEntryListPages;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class ListPageRebuilderTest extends RedisListCacheTestCase
{
    private const int USER_ID = 7;

    private ListPageStore $store;

    private ListOpens $opens;

    private ListCacheMarks $marks;

    private FakeEntryListPages $pages;

    public function testRebuildsBothOrdersOfOpenedViews(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('clear');
        $rebuilder = $this->requireRebuilder($entityManager);
        $this->opens->recordOpen(self::USER_ID, self::view(EntryView::Unread)->toKey());
        $this->opens->recordOpen(self::USER_ID, self::view(EntryView::All)->toKey());

        $rebuilder->rebuildUser(self::USER_ID);

        foreach ([EntryView::Unread, EntryView::All] as $view) {
            foreach (ListOrder::cases() as $order) {
                self::assertSame(
                    FakeEntryListPages::formatPage(self::view($view)->toQuery(self::USER_ID, $order)),
                    $this->store->findPage(self::USER_ID, self::view($view)->formatPageKey($order)),
                );
            }
        }
        self::assertCount(4, $this->pages->queries);
    }

    public function testARebuildThatDropsAnExpiredViewSavesTheOthers(): void
    {
        $clock = new MockClock(self::CLOCK_START);
        $rebuilder = $this->buildRebuilder(
            $this->requireConnection(),
            self::buildListCacheStores(self::requireRedisUrl()),
            $this->createStub(EntityManagerInterface::class),
            $clock,
        );
        $this->opens->recordOpen(self::USER_ID, self::view(EntryView::All)->toKey());
        $clock->modify('+15 days');
        $this->opens->recordOpen(self::USER_ID, self::view(EntryView::Unread)->toKey());

        $rebuilder->rebuildUser(self::USER_ID);

        $pageKey = self::view(EntryView::Unread)->formatPageKey(ListOrder::NewestFirst);
        self::assertNotNull($this->store->findPage(self::USER_ID, $pageKey));
    }

    public function testMalformedOpenIsSkipped(): void
    {
        $rebuilder = $this->requireRebuilder();
        $this->opens->recordOpen(self::USER_ID, 'not-a-view');
        $this->opens->recordOpen(self::USER_ID, self::view(EntryView::Unread)->toKey());

        $rebuilder->rebuildUser(self::USER_ID);

        self::assertCount(2, $this->pages->queries);
    }

    public function testContentFlagRebuildsEveryUserWithOpens(): void
    {
        $rebuilder = $this->requireRebuilder();
        $this->opens->recordOpen(1, self::view(EntryView::Unread)->toKey());
        $this->opens->recordOpen(2, self::view(EntryView::Unread)->toKey());
        $this->marks->markContentChanged();

        $rebuilder->rebuildDirty();

        self::assertSame([1, 1, 2, 2], $this->builtUserIds());
        self::assertFalse($this->marks->takeContentChanged());
    }

    public function testWithoutTheContentFlagOnlyDirtyUsersAreRebuilt(): void
    {
        $rebuilder = $this->requireRebuilder();
        $this->opens->recordOpen(1, self::view(EntryView::Unread)->toKey());
        $this->opens->recordOpen(2, self::view(EntryView::Unread)->toKey());
        $this->marks->markUserDirty(2);

        $rebuilder->rebuildDirty();

        self::assertSame([2, 2], $this->builtUserIds());
        self::assertSame([], $this->marks->takeDirtyUsers(10));
    }

    public function testCapsUsersPerTickAndKeepsTheRest(): void
    {
        $rebuilder = $this->requireRebuilder();
        foreach (range(1, 25) as $userId) {
            $this->marks->markUserDirty($userId);
        }

        $rebuilder->rebuildDirty();

        self::assertCount(5, $this->marks->takeDirtyUsers(100));
    }

    public function testBuildStartedBeforeAnEvictionIsNotSaved(): void
    {
        $rebuilder = $this->requireRebuilder();
        $this->opens->recordOpen(self::USER_ID, self::view(EntryView::Unread)->toKey());
        $this->pages->writeDuringBuild(function (EntryQuery $query): void {
            $this->store->evictUser($query->userId);
        });

        $rebuilder->rebuildUser(self::USER_ID);

        foreach (ListOrder::cases() as $order) {
            $pageKey = self::view(EntryView::Unread)->formatPageKey($order);
            self::assertNull($this->store->findPage(self::USER_ID, $pageKey));
        }
    }

    public function testAFillThatReadTheGenerationBeforeARebuildCannotSaveOverIt(): void
    {
        $rebuilder = $this->requireRebuilder();
        $this->opens->recordOpen(self::USER_ID, self::view(EntryView::Unread)->toKey());
        $pageKey = self::view(EntryView::Unread)->formatPageKey(ListOrder::NewestFirst);
        $fillGeneration = $this->store->readGeneration(self::USER_ID);

        $rebuilder->rebuildUser(self::USER_ID);

        self::assertFalse($this->store->savePageIfGeneration(self::USER_ID, $pageKey, 'stale fill', $fillGeneration));
        self::assertSame(
            FakeEntryListPages::formatPage(
                self::view(EntryView::Unread)->toQuery(self::USER_ID, ListOrder::NewestFirst),
            ),
            $this->store->findPage(self::USER_ID, $pageKey),
        );
    }

    public function testRebuildEveryoneReplacesEveryPageWithTheOpenedViews(): void
    {
        $rebuilder = $this->requireRebuilder();
        $this->opens->recordOpen(self::USER_ID, self::view(EntryView::Unread)->toKey());
        $stalePage = self::view(EntryView::All)->formatPageKey(ListOrder::NewestFirst);
        $generation = $this->store->readGeneration(self::USER_ID);
        $this->store->savePageIfGeneration(self::USER_ID, $stalePage, 'stale', $generation);

        self::assertSame(1, $rebuilder->rebuildEveryone());

        self::assertNull($this->store->findPage(self::USER_ID, $stalePage));
        self::assertNotNull(
            $this->store->findPage(self::USER_ID, self::view(EntryView::Unread)->formatPageKey(ListOrder::NewestFirst)),
        );
    }

    public function testWithoutRedisNothingIsBuilt(): void
    {
        $connection = new ListCacheConnection(
            new RedisConnectionFactory(''),
            new NullLogger(),
            $this->prefix(),
            'release',
        );
        $rebuilder = $this->buildRebuilder(
            $connection,
            self::buildListCacheStores(''),
            $this->createStub(EntityManagerInterface::class),
        );

        $rebuilder->rebuildUser(self::USER_ID);
        $rebuilder->rebuildDirty();

        self::assertSame(0, $rebuilder->rebuildEveryone());
        self::assertSame([], $this->pages->queries);
    }

    public function testOffRebuildsNothing(): void
    {
        $rebuilder = $this->requireRebuilder();
        self::storeListCacheStore(ListCacheStore::Off);
        $this->opens->recordOpen(self::USER_ID, self::view(EntryView::Unread)->toKey());
        $this->marks->markUserDirty(self::USER_ID);
        $this->marks->markContentChanged();

        $rebuilder->rebuildDirty();

        self::assertSame(0, $rebuilder->rebuildEveryone());
        self::assertSame([], $this->pages->queries);
        self::assertNull(
            $this->store->findPage(self::USER_ID, self::view(EntryView::Unread)->formatPageKey(ListOrder::NewestFirst)),
        );
        self::assertTrue($this->marks->takeContentChanged());
        self::assertSame([self::USER_ID], $this->marks->takeDirtyUsers(10));
    }

    private static function view(EntryView $view): ListViewModel
    {
        $model = ListViewModel::fromQuery(new EntryQuery(self::USER_ID, $view, limit: EntryQuery::MAX_LIMIT));
        self::assertNotNull($model);

        return $model;
    }

    /**
     * @return list<int>
     */
    private function builtUserIds(): array
    {
        return array_map(static fn (EntryQuery $query): int => $query->userId, $this->pages->queries);
    }

    private function requireRebuilder(?EntityManagerInterface $entityManager = null): ListPageRebuilder
    {
        return $this->buildRebuilder(
            $this->requireConnection(),
            self::buildListCacheStores(self::requireRedisUrl()),
            $entityManager ?? $this->createStub(EntityManagerInterface::class),
        );
    }

    private function buildRebuilder(
        ListCacheConnection $connection,
        ListCacheStores $switch,
        EntityManagerInterface $entityManager,
        MockClock $clock = new MockClock(self::CLOCK_START),
    ): ListPageRebuilder {
        $this->store = new ListPageStore($connection, $switch, $clock);
        $this->opens = new ListOpens($connection, $this->store, $clock);
        $this->marks = new ListCacheMarks($connection);
        $this->pages = new FakeEntryListPages();

        return new ListPageRebuilder(
            $this->store,
            $this->opens,
            $this->marks,
            $this->pages,
            $entityManager,
        );
    }
}
