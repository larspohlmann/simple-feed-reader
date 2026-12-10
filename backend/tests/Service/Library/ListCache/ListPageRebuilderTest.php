<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\User;
use App\Enum\EntryView;
use App\Enum\ListCacheStore;
use App\Enum\ListOrder;
use App\Repository\EntryQuery;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Library\ListCache\ListPageRebuilder;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Library\ListCache\Model\StoredListPageModel;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\ListCache\CountingEntryListPages;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\NetworkFeedSubscriptions;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

final class ListPageRebuilderTest extends ApiTestCase
{
    use SwitchesListCache;

    private const string DEADLINE = '2027-01-01T00:00:00Z';

    private MockClock $clock;

    private int $userId;

    private int $entryId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock = new MockClock('2026-12-09T10:00:00Z');
        self::getContainer()->set(ClockInterface::class, $this->clock);
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
    }

    public function testAStaleOnlyRebuildLeavesAPageThatWouldHitAlone(): void
    {
        $this->warmUnreadAndAllViews('stale-only-hit@example.com');

        $builds = $this->countStaleRebuildBuilds();

        self::assertSame(0, $builds);
    }

    public function testAStaleOnlyRebuildLeavesAPatchablePageAlone(): void
    {
        $this->warmUnreadAndAllViews('stale-only-patchable@example.com');
        $this->recordReadFlag(true);

        $builds = $this->countStaleRebuildBuilds();

        self::assertSame(0, $builds);
    }

    public function testAStaleOnlyRebuildRebuildsEveryViewAfterAReaderWideChange(): void
    {
        $this->warmUnreadAndAllViews('stale-only-reader-wide@example.com');
        $this->userChanges()->recordReaderWide($this->userId);

        $builds = $this->countStaleRebuildBuilds();

        self::assertSame(4, $builds);
        $latest = $this->userChanges()->findLatestId($this->userId);
        foreach ([EntryView::Unread, EntryView::All] as $view) {
            foreach (ListOrder::cases() as $order) {
                self::assertSame($latest, $this->findStoredPage($view, $order)->stamp);
            }
        }
    }

    public function testAStaleOnlyRebuildRebuildsOnlyTheUnreadViewAfterAMarkUnread(): void
    {
        $user = $this->seedReaderWithOneEntry('stale-only-mark-unread@example.com');
        $state = new EntryState($user, $this->requireEntry());
        $state->hide($this->clock->now());
        $this->entityManager()->persist($state);
        $this->entityManager()->flush();
        $this->warmViews();
        $warmedAt = $this->clock->now();
        $this->clock->modify('+1 minute');
        $this->recordReadFlag(false);

        $builds = $this->countStaleRebuildBuilds();

        self::assertSame(2, $builds);
        foreach (ListOrder::cases() as $order) {
            self::assertEquals($warmedAt, $this->findStoredPage(EntryView::All, $order)->builtAt);
            self::assertEquals($this->clock->now(), $this->findStoredPage(EntryView::Unread, $order)->builtAt);
        }
    }

    public function testTheDirtyPathRebuildsOnlyStaleViews(): void
    {
        $this->warmUnreadAndAllViews('dirty-path-stale-only@example.com');
        $this->marks()->markUserDirty($this->userId);

        $builds = $this->countDirtyRebuildBuilds();

        self::assertSame(0, $builds);
    }

    public function testAPassedDeadlineDefersADirtyReaderWhosePagesAreAllCurrent(): void
    {
        $this->warmUnreadAndAllViews('deadline-before-stale-check@example.com');
        $this->marks()->markUserDirty($this->userId);

        $report = $this->rebuilder()->rebuildDirty($this->clock->now());

        self::assertSame(0, $report->rebuiltUsers);
        self::assertSame(1, $report->deferredUsers);
        self::assertSame([$this->userId], $this->marks()->takeDirtyUsers());
    }

    public function testAContentTokenStillRebuildsEveryOpenedView(): void
    {
        $this->warmUnreadAndAllViews('content-token-every-view@example.com');
        $this->marks()->markUserDirty($this->userId);
        $this->marks()->markContentChanged();

        $builds = $this->countDirtyRebuildBuilds();

        self::assertSame(4, $builds);
    }

    public function testAStaleOnlyRebuildWithTheStoreOffDoesNothing(): void
    {
        $this->warmUnreadAndAllViews('stale-only-off@example.com');
        $this->userChanges()->recordReaderWide($this->userId);
        self::storeListCacheStore(ListCacheStore::Off);

        $builds = $this->countStaleRebuildBuilds();

        self::assertSame(0, $builds);
    }

    private function warmUnreadAndAllViews(string $email): void
    {
        $this->seedReaderWithOneEntry($email);
        $this->warmViews();
    }

    private function seedReaderWithOneEntry(string $email): User
    {
        $user = $this->factory()->create($email);
        $this->userId = $user->requireId();
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $subscription = $fixtures->subscribe($user, NetworkFeedSubscriptions::PLAIN);
        $this->entryId = $fixtures->persistPost($subscription, 'kept', '2026-10-05T00:00:00Z')->requireId();

        return $user;
    }

    /** Opens both views and consumes the content token the fixtures' writes left, so each test starts warm. */
    private function warmViews(): void
    {
        foreach ([EntryView::Unread, EntryView::All] as $view) {
            $this->opens()->recordOpen($this->userId, self::buildView($view)->toKey());
        }
        $this->marks()->markContentChanged();

        $builds = $this->countDirtyRebuildBuilds();

        self::assertSame(4, $builds);
    }

    private function recordReadFlag(bool $isHidden): void
    {
        $this->userChanges()->recordEntryStates(
            $this->userId,
            [new RecordedEntryStateModel($this->entryId, $isHidden, null)],
        );
    }

    private function countStaleRebuildBuilds(): int
    {
        $before = $this->countingBuilds()->builds;
        $this->rebuilder()->rebuildStaleViews($this->userId);

        return $this->countingBuilds()->builds - $before;
    }

    private function countDirtyRebuildBuilds(): int
    {
        $before = $this->countingBuilds()->builds;
        $this->rebuilder()->rebuildDirty(new \DateTimeImmutable(self::DEADLINE));

        return $this->countingBuilds()->builds - $before;
    }

    private function findStoredPage(EntryView $view, ListOrder $order): StoredListPageModel
    {
        $page = $this->store()->findPage($this->userId, self::buildView($view)->formatPageKey($order));
        self::assertNotNull($page);

        return $page;
    }

    private static function buildView(EntryView $view): ListViewModel
    {
        $model = ListViewModel::fromQuery(new EntryQuery(1, $view, limit: EntryQuery::MAX_LIMIT));
        self::assertNotNull($model);

        return $model;
    }

    private function requireEntry(): Entry
    {
        $entry = $this->entityManager()->find(Entry::class, $this->entryId);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry;
    }

    private function countingBuilds(): CountingEntryListPages
    {
        $builds = self::getContainer()->get(CountingEntryListPages::class);
        self::assertInstanceOf(CountingEntryListPages::class, $builds);

        return $builds;
    }

    private function rebuilder(): ListPageRebuilder
    {
        $rebuilder = self::getContainer()->get(ListPageRebuilder::class);
        self::assertInstanceOf(ListPageRebuilder::class, $rebuilder);

        return $rebuilder;
    }
}
