<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Enum\EntryView;
use App\Enum\ListCacheStore;
use App\Repository\EntryQuery;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;
use App\Service\Library\ListCache\ListCacheKeys;
use App\Service\Library\ListCache\ListCachePool;
use App\Service\Library\ListCache\ListCacheStores;
use App\Service\Library\ListCache\ListCacheUpkeep;
use App\Service\Library\ListCache\ListPageRebuilder;
use App\Service\Library\ListCache\Model\ListPageSource;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\CountingPruneableAdapter;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\SeedsUsers;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class ListCacheUpkeepTest extends DbTestCase
{
    use ReadsListCacheServices;
    use SeedsUsers;
    use SwitchesListCache;

    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-09T10:00:00Z');
        self::getContainer()->set(ClockInterface::class, $this->clock);
        self::switchToEmptyListCacheStore(ListCacheStore::Filesystem);
    }

    public function testChangesOlderThanTheRetentionArePrunedOnEveryTick(): void
    {
        $userId = $this->user('upkeep-retention@example.com')->requireId();
        $this->userChanges()->recordUnclassified($userId);
        $this->clock->modify('+1 hour');
        $this->userChanges()->recordUnclassified($userId);
        $this->clock->modify('+15 days');
        $this->userChanges()->recordUnclassified($userId);

        $this->clock->modify('-1 hour +1 day +1 second');
        $prunedFirst = $this->upkeep()->runTick($this->buildOpenDeadline())->prunedChanges;
        $this->clock->modify('+1 hour');
        $prunedAnHourLater = $this->upkeep()->runTick($this->buildOpenDeadline())->prunedChanges;

        self::assertSame([1, 1], [$prunedFirst, $prunedAnHourLater]);
        self::assertCount(1, $this->userChanges()->findSince($userId, 0)->changes);
    }

    public function testPruningNeverDropsAChangeALivePageStillNeeds(): void
    {
        $userId = $this->user('upkeep-live-page@example.com')->requireId();
        $query = new EntryQuery($userId, EntryView::All, limit: EntryQuery::MAX_LIMIT);
        self::assertSame(ListPageSource::DatabaseCached, $this->entryListPages()->buildPage($query)->source);
        $this->clock->modify('+1 second');
        $this->userChanges()->recordEntryStates($userId, [new RecordedEntryStateModel(5, true, null)]);

        $this->clock->modify('+15 days -2 seconds');
        $this->userChanges()->pruneExpired();

        self::assertCount(1, $this->userChanges()->findSince($userId, 0)->changes);
        self::assertSame(ListPageSource::CachePatched, $this->entryListPages()->buildPage($query)->source);
    }

    public function testThePoolIsPrunedOncePerDay(): void
    {
        $pool = new CountingPruneableAdapter();
        $upkeep = $this->buildUpkeepOn($pool);

        $upkeep->runTick($this->buildOpenDeadline());
        $this->clock->modify('+23 hours');
        $upkeep->runTick($this->buildOpenDeadline());
        self::assertSame(1, $pool->prunes);

        $this->clock->modify('+1 hour');
        $upkeep->runTick($this->buildOpenDeadline());
        self::assertSame(2, $pool->prunes);
    }

    public function testAPassedDeadlineLeavesThePoolPruneToTheNextRun(): void
    {
        $pool = new CountingPruneableAdapter();
        $upkeep = $this->buildUpkeepOn($pool);

        $upkeep->runTick($this->clock->now());
        self::assertSame(0, $pool->prunes);

        $upkeep->runTick($this->buildOpenDeadline());
        self::assertSame(1, $pool->prunes);
    }

    public function testRedisIsNeverPruned(): void
    {
        $pool = $this->createMock(AdapterInterface::class);
        $pool->expects($this->never())->method($this->anything());

        $this->buildUpkeepOn($pool)->runTick($this->buildOpenDeadline());
    }

    private function buildUpkeepOn(AdapterInterface $adapter): ListCacheUpkeep
    {
        $stores = self::getContainer()->get(ListCacheStores::class);
        self::assertInstanceOf(ListCacheStores::class, $stores);
        $pool = new ListCachePool(
            $stores,
            $this->keys(),
            new ServiceLocator(['filesystem' => static fn (): AdapterInterface => $adapter]),
            new NullLogger(),
        );

        $rebuilder = self::getContainer()->get(ListPageRebuilder::class);
        self::assertInstanceOf(ListPageRebuilder::class, $rebuilder);

        return new ListCacheUpkeep($this->userChanges(), $rebuilder, $pool, $this->keys(), $this->clock);
    }

    private function buildOpenDeadline(): \DateTimeImmutable
    {
        return $this->clock->now()->modify('+1 minute');
    }

    private function upkeep(): ListCacheUpkeep
    {
        $upkeep = self::getContainer()->get(ListCacheUpkeep::class);
        self::assertInstanceOf(ListCacheUpkeep::class, $upkeep);

        return $upkeep;
    }

    private function entryListPages(): EntryListPagesInterface
    {
        $pages = self::getContainer()->get(EntryListPagesInterface::class);
        self::assertInstanceOf(EntryListPagesInterface::class, $pages);

        return $pages;
    }

    private function keys(): ListCacheKeys
    {
        $keys = self::getContainer()->get(ListCacheKeys::class);
        self::assertInstanceOf(ListCacheKeys::class, $keys);

        return $keys;
    }
}
