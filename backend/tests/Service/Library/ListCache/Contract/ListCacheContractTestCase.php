<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache\Contract;

use App\Enum\EntryView;
use App\Enum\ListCacheStore;
use App\Enum\ListOrder;
use App\Repository\EntryQuery;
use App\Repository\UserRepository;
use App\Service\Foundation\UserChanges\UserChanges;
use App\Service\Library\ListCache\ListCacheKeys;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListCachePool;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageFiller;
use App\Service\Library\ListCache\ListPageRebuilder;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Library\ListCache\Model\StoredListPageModel;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\FakeEntryListPages;
use App\Tests\Support\ListCache\ListCacheTestPrefix;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\SeedsUsers;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

/** What every list-cache store keeps: pages, opens, marks and rebuilds behave the same on each pool. */
abstract class ListCacheContractTestCase extends DbTestCase
{
    use SeedsUsers;
    use SwitchesListCache;

    private const int USER_ID = 7;
    private const int OTHER_USER_ID = 8;
    private const string PAGE = '{"entries":[]}';

    private MockClock $clock;

    abstract protected static function store(): ListCacheStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-09T10:00:00Z');
        self::getContainer()->set(ClockInterface::class, $this->clock);
        self::switchToEmptyListCacheStore(static::store());
    }

    public function testASavedPageComesBackWithItsStampAndTimes(): void
    {
        $page = new StoredListPageModel(self::PAGE, 4, $this->clock->now(), $this->clock->now()->modify('+1 second'));

        self::assertTrue($this->pages()->savePage(self::USER_ID, self::pageKey(EntryView::All), $page));

        self::assertEquals($page, $this->pages()->findPage(self::USER_ID, self::pageKey(EntryView::All)));
    }

    public function testAReleaseReadsNoPageAnotherReleaseStored(): void
    {
        $this->savePage(self::USER_ID, self::pageKey(EntryView::All));
        $otherRelease = new ListPageStore($this->pool(), new ListCacheKeys(ListCacheTestPrefix::build(), 'other'));

        self::assertNull($otherRelease->findPage(self::USER_ID, self::pageKey(EntryView::All)));
        self::assertNotNull($this->pages()->findPage(self::USER_ID, self::pageKey(EntryView::All)));
    }

    public function testDeleteViewPagesDropsBothOrdersOfTheGivenViewsOnly(): void
    {
        foreach ([EntryView::Unread, EntryView::All] as $view) {
            foreach (ListOrder::cases() as $order) {
                $this->savePage(self::USER_ID, self::pageKey($view, $order));
            }
        }
        $this->savePage(self::OTHER_USER_ID, self::pageKey(EntryView::Unread));

        $this->pages()->deleteViewPages(self::USER_ID, [self::view(EntryView::Unread)->toKey()]);

        foreach (ListOrder::cases() as $order) {
            self::assertNull($this->pages()->findPage(self::USER_ID, self::pageKey(EntryView::Unread, $order)));
            self::assertNotNull($this->pages()->findPage(self::USER_ID, self::pageKey(EntryView::All, $order)));
        }
        self::assertNotNull($this->pages()->findPage(self::OTHER_USER_ID, self::pageKey(EntryView::Unread)));
    }

    public function testRecordOpenIsNewOnlyOnce(): void
    {
        $viewKey = self::view(EntryView::All)->toKey();

        self::assertTrue($this->opens()->recordOpen(self::USER_ID, $viewKey));
        self::assertFalse($this->opens()->recordOpen(self::USER_ID, $viewKey));
        $this->clock->modify('+2 hours');
        self::assertFalse($this->opens()->recordOpen(self::USER_ID, $viewKey));
        self::assertSame([$viewKey], $this->opens()->findOpenedViewKeys(self::USER_ID));
    }

    public function testAnOpenIsRewrittenOnlyAfterAnHour(): void
    {
        $viewKey = self::view(EntryView::All)->toKey();
        $this->opens()->recordOpen(self::USER_ID, $viewKey);
        $this->pool()->deleteItems([$this->keys()->usersKey()]);

        $this->clock->modify('+59 minutes');
        $this->opens()->recordOpen(self::USER_ID, $viewKey);
        self::assertSame([], $this->opens()->findUsersWithOpens());

        $this->clock->modify('+2 minutes');
        $this->opens()->recordOpen(self::USER_ID, $viewKey);
        self::assertSame([self::USER_ID], $this->opens()->findUsersWithOpens());
    }

    public function testOldOpensAndTheirPagesAreDropped(): void
    {
        $this->opens()->recordOpen(self::USER_ID, self::view(EntryView::All)->toKey());
        foreach (ListOrder::cases() as $order) {
            $this->savePage(self::USER_ID, self::pageKey(EntryView::All, $order));
        }

        $this->clock->modify('+14 days +1 second');

        self::assertSame([], $this->opens()->findOpenedViewKeys(self::USER_ID));
        self::assertSame([], $this->opens()->findUsersWithOpens());
        foreach (ListOrder::cases() as $order) {
            self::assertNull($this->pages()->findPage(self::USER_ID, self::pageKey(EntryView::All, $order)));
        }
    }

    public function testOnlyTheNewestFortyOpensAreKeptAndTheOldestViewsLoseTheirPages(): void
    {
        $viewKeys = array_map(
            static fn (int $tagId): string => self::view(EntryView::All, $tagId)->toKey(),
            range(1, ListOpens::MAX_OPENS_PER_USER + 1),
        );
        foreach ($viewKeys as $viewKey) {
            $this->opens()->recordOpen(self::USER_ID, $viewKey);
            $this->savePage(self::USER_ID, ListViewModel::formatViewPageKey($viewKey, ListOrder::NewestFirst));
            $this->clock->modify('+1 second');
        }

        $opened = $this->opens()->findOpenedViewKeys(self::USER_ID);

        self::assertCount(ListOpens::MAX_OPENS_PER_USER, $opened);
        self::assertNotContains($viewKeys[0], $opened);
        self::assertNull($this->pages()->findPage(
            self::USER_ID,
            ListViewModel::formatViewPageKey($viewKeys[0], ListOrder::NewestFirst),
        ));
        self::assertNotNull($this->pages()->findPage(
            self::USER_ID,
            ListViewModel::formatViewPageKey($viewKeys[1], ListOrder::NewestFirst),
        ));
    }

    public function testForgetUserDropsTheirOpensAndPagesOnly(): void
    {
        foreach ([self::USER_ID, self::OTHER_USER_ID] as $userId) {
            $this->opens()->recordOpen($userId, self::view(EntryView::All)->toKey());
            $this->savePage($userId, self::pageKey(EntryView::All));
        }

        $this->opens()->forgetUser(self::USER_ID);

        self::assertSame([], $this->opens()->findOpenedViewKeys(self::USER_ID));
        self::assertNull($this->pages()->findPage(self::USER_ID, self::pageKey(EntryView::All)));
        self::assertSame([self::OTHER_USER_ID], $this->opens()->findUsersWithOpens());
        self::assertSame(
            [self::view(EntryView::All)->toKey()],
            $this->opens()->findOpenedViewKeys(self::OTHER_USER_ID),
        );
        self::assertNotNull($this->pages()->findPage(self::OTHER_USER_ID, self::pageKey(EntryView::All)));
    }

    public function testAMalformedOpensItemReadsAsEmpty(): void
    {
        self::assertTrue($this->pool()->saveValue($this->keys()->formatOpensKey(self::USER_ID), 'garbage', 60));

        self::assertSame([], $this->opens()->findOpenedViewKeys(self::USER_ID));
        self::assertTrue($this->opens()->recordOpen(self::USER_ID, self::view(EntryView::All)->toKey()));
    }

    public function testDirtyUsersAreTakenOnce(): void
    {
        $this->marks()->markUserDirty(1);

        self::assertSame([1], $this->marks()->takeDirtyUsers());
        self::assertSame([], $this->marks()->takeDirtyUsers());
    }

    public function testMarkingDirtyAddsToTheSet(): void
    {
        $this->marks()->markUserDirty(1);
        $this->marks()->markUsersDirty([2, 3]);

        $dirty = $this->marks()->takeDirtyUsers();
        sort($dirty);
        self::assertSame([1, 2, 3], $dirty);
    }

    public function testAContentChangeIsUnseenUntilRecorded(): void
    {
        self::assertNull($this->marks()->findUnseenContentToken());

        $this->marks()->markContentChanged();
        $token = $this->marks()->findUnseenContentToken();
        self::assertNotNull($token);
        $this->marks()->recordContentSeen($token);
        self::assertNull($this->marks()->findUnseenContentToken());

        $this->marks()->markContentChanged();
        $next = $this->marks()->findUnseenContentToken();
        self::assertNotNull($next);
        self::assertNotSame($token, $next);
    }

    public function testRebuildsBothOrdersOfOpenedViews(): void
    {
        $userId = $this->user('contract-rebuild@example.com')->requireId();
        $this->userChanges()->recordUnclassified($userId);
        $stamp = $this->userChanges()->findLatestId($userId);
        self::assertGreaterThan(0, $stamp);
        $builds = new FakeEntryListPages();
        $this->opens()->recordOpen($userId, self::view(EntryView::Unread)->toKey());
        $this->opens()->recordOpen($userId, self::view(EntryView::All)->toKey());

        $this->buildRebuilder($builds)->rebuildUser($userId);

        foreach ([EntryView::Unread, EntryView::All] as $view) {
            foreach (ListOrder::cases() as $order) {
                $page = $this->pages()->findPage($userId, self::pageKey($view, $order));
                self::assertNotNull($page);
                $query = self::view($view)->toQuery($userId, $order);
                self::assertSame(FakeEntryListPages::formatPage($query), $page->json);
                self::assertSame($stamp, $page->stamp);
            }
        }
        self::assertCount(4, $builds->queries);
    }

    public function testContentChangeRebuildsEveryUserWithOpens(): void
    {
        $builds = new FakeEntryListPages();
        [$first, $second] = $this->seedReadersWithAnOpenView(2);
        $this->marks()->markContentChanged();

        $report = $this->buildRebuilder($builds)->rebuildDirty($this->noDeadline());

        self::assertSame([$first, $first, $second, $second], self::collectBuiltUserIds($builds));
        self::assertNull($this->marks()->findUnseenContentToken());
        self::assertSame(2, $report->rebuiltUsers);
        self::assertSame(0, $report->deferredUsers);
    }

    public function testWithoutAContentChangeOnlyDirtyUsersAreRebuilt(): void
    {
        $builds = new FakeEntryListPages();
        [, $second] = $this->seedReadersWithAnOpenView(2);
        $this->marks()->markUserDirty($second);

        $this->buildRebuilder($builds)->rebuildDirty($this->noDeadline());

        self::assertSame([$second, $second], self::collectBuiltUserIds($builds));
        self::assertSame([], $this->marks()->takeDirtyUsers());
    }

    public function testARebuildStampsEveryPageOfAReaderWithTheStampReadBeforeItsFirstBuild(): void
    {
        $userId = $this->user('contract-one-stamp@example.com')->requireId();
        $this->userChanges()->recordUnclassified($userId);
        $stamp = $this->userChanges()->findLatestId($userId);
        $this->opens()->recordOpen($userId, self::view(EntryView::Unread)->toKey());
        $builds = new FakeEntryListPages();
        $builds->writeDuringBuild(fn (EntryQuery $query) => $this->userChanges()->recordUnclassified($query->userId));

        $this->buildRebuilder($builds)->rebuildUser($userId);

        foreach (ListOrder::cases() as $order) {
            $page = $this->pages()->findPage($userId, self::pageKey(EntryView::Unread, $order));
            self::assertSame($stamp, $page?->stamp);
        }
    }

    public function testABudgetStopsBetweenReadersAndKeepsTheRestDirty(): void
    {
        $builds = new FakeEntryListPages();
        $builds->writeDuringBuild($this->advanceFifteenSeconds(...));
        [$first, $second, $third] = $this->seedReadersWithAnOpenView(3);
        $this->marks()->markUsersDirty([$first, $second, $third]);

        $report = $this->buildRebuilder($builds)->rebuildDirty($this->clock->now()->modify('+45 seconds'));

        self::assertSame(2, $report->rebuiltUsers);
        self::assertSame(1, $report->deferredUsers);
        self::assertSame([$first, $first, $second, $second], self::collectBuiltUserIds($builds));
        self::assertSame([$third], $this->marks()->takeDirtyUsers());
    }

    public function testABudgetStopsBetweenViewsAndKeepsTheCutReaderDirty(): void
    {
        $builds = new FakeEntryListPages();
        $builds->writeDuringBuild($this->advanceFifteenSeconds(...));
        [$reader] = $this->seedReadersWithAnOpenView(1);
        $this->opens()->recordOpen($reader, self::view(EntryView::All)->toKey());
        $this->marks()->markUserDirty($reader);

        $report = $this->buildRebuilder($builds)->rebuildDirty($this->clock->now()->modify('+20 seconds'));

        self::assertSame(0, $report->rebuiltUsers);
        self::assertSame(1, $report->deferredUsers);
        self::assertCount(2, $builds->queries);
        self::assertSame([$reader], $this->marks()->takeDirtyUsers());
    }

    public function testAContentChangeIsSeenOnlyAfterEveryReaderIsDone(): void
    {
        $builds = new FakeEntryListPages();
        $builds->writeDuringBuild($this->advanceFifteenSeconds(...));
        $this->seedReadersWithAnOpenView(2);
        $this->marks()->markContentChanged();

        $cut = $this->buildRebuilder($builds)->rebuildDirty($this->clock->now()->modify('+30 seconds'));

        self::assertSame(1, $cut->rebuiltUsers);
        self::assertNotNull($this->marks()->findUnseenContentToken());

        $this->buildRebuilder($builds)->rebuildDirty($this->noDeadline());

        self::assertNull($this->marks()->findUnseenContentToken());
    }

    public function testAPassedDeadlineRebuildsNobodyAndDefersEveryone(): void
    {
        $builds = new FakeEntryListPages();
        [$first, $second] = $this->seedReadersWithAnOpenView(2);
        $this->marks()->markUsersDirty([$first, $second]);

        $report = $this->buildRebuilder($builds)->rebuildDirty($this->clock->now());

        self::assertSame(0, $report->rebuiltUsers);
        self::assertSame(2, $report->deferredUsers);
        self::assertSame([], $builds->queries);
        self::assertSame([$first, $second], $this->marks()->takeDirtyUsers());
    }

    public function testAWriteDuringARebuildKeepsTheReaderDirty(): void
    {
        $builds = new FakeEntryListPages();
        [$reader] = $this->seedReadersWithAnOpenView(1);
        $builds->writeDuringBuild(function () use ($reader): void {
            $this->marks()->markUserDirty($reader);
        });
        $this->marks()->markUserDirty($reader);

        $this->buildRebuilder($builds)->rebuildDirty($this->noDeadline());

        self::assertContains($reader, $this->marks()->takeDirtyUsers());
    }

    public function testADeletedReaderStillListedInTheCacheIsSkippedAndForgotten(): void
    {
        $builds = new FakeEntryListPages();
        [$deleted, $kept] = $this->seedReadersWithAnOpenView(2);
        $this->savePage($deleted, self::pageKey(EntryView::Unread));
        $this->entityManager->remove($this->users()->getById($deleted));
        $this->entityManager->flush();
        $this->marks()->markUsersDirty([$deleted, $kept]);
        $this->marks()->markContentChanged();

        $report = $this->buildRebuilder($builds)->rebuildDirty($this->noDeadline());

        self::assertSame([$kept, $kept], self::collectBuiltUserIds($builds));
        self::assertSame(2, $report->rebuiltUsers);
        self::assertSame([$kept], $this->opens()->findUsersWithOpens());
        self::assertSame([], $this->opens()->findOpenedViewKeys($deleted));
        self::assertNull($this->pages()->findPage($deleted, self::pageKey(EntryView::Unread)));
    }

    public function testMalformedOpenIsSkipped(): void
    {
        $builds = new FakeEntryListPages();
        $userId = $this->user('contract-malformed@example.com')->requireId();
        $this->opens()->recordOpen($userId, 'not-a-view');
        $this->opens()->recordOpen($userId, self::view(EntryView::Unread)->toKey());

        $this->buildRebuilder($builds)->rebuildUser($userId);

        self::assertCount(2, $builds->queries);
    }

    private static function view(EntryView $view, ?int $tagId = null): ListViewModel
    {
        $model = ListViewModel::fromQuery(
            new EntryQuery(self::USER_ID, $view, tagId: $tagId, limit: EntryQuery::MAX_LIMIT),
        );
        self::assertNotNull($model);

        return $model;
    }

    private static function pageKey(EntryView $view, ListOrder $order = ListOrder::NewestFirst): string
    {
        return self::view($view)->formatPageKey($order);
    }

    /**
     * @return list<int>
     */
    private static function collectBuiltUserIds(FakeEntryListPages $builds): array
    {
        $userIds = array_map(static fn (EntryQuery $query): int => $query->userId, $builds->queries);
        sort($userIds);

        return $userIds;
    }

    private function savePage(int $userId, string $pageKey): void
    {
        $now = $this->clock->now();
        $page = new StoredListPageModel(self::PAGE, 0, $now, $now);
        self::assertTrue($this->pages()->savePage($userId, $pageKey, $page));
    }

    /**
     * @return list<int> the readers' ids, in the order they were seeded
     */
    private function seedReadersWithAnOpenView(int $count): array
    {
        $userIds = [];
        foreach (range(1, $count) as $index) {
            $userId = $this->user(\sprintf('contract-reader-%d@example.com', $index))->requireId();
            $this->opens()->recordOpen($userId, self::view(EntryView::Unread)->toKey());
            $userIds[] = $userId;
        }
        $this->recordSeedingSeen();

        return $userIds;
    }

    /** Creating an account writes content the list cache watches. */
    private function recordSeedingSeen(): void
    {
        $token = $this->marks()->findUnseenContentToken();
        if ($token !== null) {
            $this->marks()->recordContentSeen($token);
        }
    }

    private function advanceFifteenSeconds(): void
    {
        $this->clock->modify('+15 seconds');
    }

    private function noDeadline(): \DateTimeImmutable
    {
        return $this->clock->now()->modify('+1 hour');
    }

    private function buildRebuilder(FakeEntryListPages $builds): ListPageRebuilder
    {
        return new ListPageRebuilder(
            new ListPageFiller($builds, $this->pages(), $this->userChanges(), $this->clock),
            $this->opens(),
            $this->marks(),
            $this->pages(),
            $this->userChanges(),
            $this->entityManager,
            $this->users(),
            $this->clock,
        );
    }

    private function users(): UserRepository
    {
        $users = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);

        return $users;
    }

    private function pages(): ListPageStore
    {
        $pages = self::getContainer()->get(ListPageStore::class);
        self::assertInstanceOf(ListPageStore::class, $pages);

        return $pages;
    }

    private function opens(): ListOpens
    {
        $opens = self::getContainer()->get(ListOpens::class);
        self::assertInstanceOf(ListOpens::class, $opens);

        return $opens;
    }

    private function marks(): ListCacheMarks
    {
        $marks = self::getContainer()->get(ListCacheMarks::class);
        self::assertInstanceOf(ListCacheMarks::class, $marks);

        return $marks;
    }

    private function pool(): ListCachePool
    {
        $pool = self::getContainer()->get(ListCachePool::class);
        self::assertInstanceOf(ListCachePool::class, $pool);

        return $pool;
    }

    private function keys(): ListCacheKeys
    {
        $keys = self::getContainer()->get(ListCacheKeys::class);
        self::assertInstanceOf(ListCacheKeys::class, $keys);

        return $keys;
    }

    private function userChanges(): UserChanges
    {
        $userChanges = self::getContainer()->get(UserChanges::class);
        self::assertInstanceOf(UserChanges::class, $userChanges);

        return $userChanges;
    }
}
