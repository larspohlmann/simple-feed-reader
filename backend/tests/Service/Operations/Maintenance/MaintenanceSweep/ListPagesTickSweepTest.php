<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance\MaintenanceSweep;

use App\Enum\EntryView;
use App\Enum\ListCacheStore;
use App\Enum\ListOrder;
use App\Repository\EntryQuery;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Operations\Maintenance\MaintenanceSweep\ListPagesTickSweep;
use App\Service\Operations\Maintenance\MaintenanceTick;
use App\Service\Operations\Maintenance\Model\ListPagesSweepReportModel;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\SeedsUsers;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

final class ListPagesTickSweepTest extends DbTestCase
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

    public function testTheSweepRunsLast(): void
    {
        $tick = self::getContainer()->get(MaintenanceTick::class);
        self::assertInstanceOf(MaintenanceTick::class, $tick);
        $sweeps = new \ReflectionProperty(MaintenanceTick::class, 'sweeps')->getValue($tick);
        self::assertIsIterable($sweeps);

        $names = array_keys(iterator_to_array($sweeps));

        self::assertSame('listPages', end($names));
    }

    public function testTheSweepRebuildsWithinTheTickDeadline(): void
    {
        $userId = $this->seedDirtyReader();

        $passed = $this->sweep()->run($this->clock->now());

        self::assertEquals(new ListPagesSweepReportModel(0, 1, 0), $passed);
        self::assertNull($this->findUnreadPage($userId));

        $open = $this->sweep()->run($this->clock->now()->modify('+1 minute'));

        self::assertEquals(new ListPagesSweepReportModel(1, 0, 0), $open);
        self::assertNotNull($this->findUnreadPage($userId));
    }

    public function testIdleReportIsAllZero(): void
    {
        self::assertEquals(new ListPagesSweepReportModel(0, 0, 0), $this->sweep()->idleReport());
    }

    private function seedDirtyReader(): int
    {
        $userId = $this->user('list-pages-sweep@example.com')->requireId();
        $this->opens()->recordOpen($userId, self::buildUnreadView($userId)->toKey());
        $token = $this->marks()->findUnseenContentToken();
        if ($token !== null) {
            $this->marks()->recordContentSeen($token);
        }
        $this->marks()->markUserDirty($userId);

        return $userId;
    }

    private function findUnreadPage(int $userId): ?string
    {
        $pageKey = self::buildUnreadView($userId)->formatPageKey(ListOrder::NewestFirst);

        return $this->store()->findPage($userId, $pageKey)?->json;
    }

    private static function buildUnreadView(int $userId): ListViewModel
    {
        $view = ListViewModel::fromQuery(new EntryQuery($userId, EntryView::Unread, limit: EntryQuery::MAX_LIMIT));
        self::assertNotNull($view);

        return $view;
    }

    private function sweep(): ListPagesTickSweep
    {
        $sweep = self::getContainer()->get(ListPagesTickSweep::class);
        self::assertInstanceOf(ListPagesTickSweep::class, $sweep);

        return $sweep;
    }
}
