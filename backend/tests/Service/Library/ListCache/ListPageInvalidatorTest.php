<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageInvalidator;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Library\ListCache\Model\ReadStateModel;
use Symfony\Component\Clock\MockClock;

final class ListPageInvalidatorTest extends RedisListCacheTestCase
{
    private const int USER_ID = 11;
    private const string ALL_PAGE = 'v=all;s=;t=;g=;n=|desc';
    private const string UNREAD_PAGE = 'v=unread;s=;t=;g=;n=|asc';
    private const string PAGE = '{"entries":[{"id":5,"isHidden":false,"isViewed":false},'
        . '{"id":6,"isHidden":false,"isViewed":false}],"nextCursor":null}';

    private ListPageStore $store;

    private ListCacheMarks $marks;

    private ListPageInvalidator $invalidator;

    private ListOpens $opens;

    protected function setUp(): void
    {
        $connection = $this->requireConnection();
        $this->store = new ListPageStore($connection);
        $this->marks = new ListCacheMarks($connection);
        $this->opens = new ListOpens($connection, $this->store, new MockClock('2026-12-07T10:00:00Z'));
        $this->invalidator = new ListPageInvalidator($this->store, $this->opens, $this->marks);
    }

    public function testPatchReadStatesRewritesEveryPageAndMarksTheUserDirty(): void
    {
        $this->savePages([self::ALL_PAGE => self::PAGE, self::UNREAD_PAGE => self::PAGE]);

        $this->invalidator->patchReadStates(self::USER_ID, [5 => new ReadStateModel(true, null)]);

        self::assertSame(
            '{"entries":[{"id":5,"isHidden":true,"isViewed":false},{"id":6,"isHidden":false,"isViewed":false}],'
                . '"nextCursor":null}',
            $this->store->findPage(self::USER_ID, self::ALL_PAGE),
        );
        self::assertSame(
            '{"entries":[{"id":6,"isHidden":false,"isViewed":false}],"nextCursor":null}',
            $this->store->findPage(self::USER_ID, self::UNREAD_PAGE),
        );
        self::assertSame([self::USER_ID], $this->marks->takeDirtyUsers(10));
    }

    public function testMarkingUnreadEvictsOnlyTheUnreadPages(): void
    {
        $this->savePages([self::ALL_PAGE => self::PAGE, self::UNREAD_PAGE => self::PAGE]);

        $this->invalidator->patchReadStates(self::USER_ID, [5 => new ReadStateModel(false, null)]);

        self::assertSame(self::PAGE, $this->store->findPage(self::USER_ID, self::ALL_PAGE));
        self::assertNull($this->store->findPage(self::USER_ID, self::UNREAD_PAGE));
    }

    public function testAPageThatDoesNotDecodeIsEvictedInsteadOfFailing(): void
    {
        $this->savePages([self::ALL_PAGE => '{"entries":', 'not a page key' => self::PAGE]);

        $this->invalidator->patchReadStates(self::USER_ID, [5 => new ReadStateModel(true, null)]);

        self::assertNull($this->store->findPage(self::USER_ID, self::ALL_PAGE));
        self::assertNull($this->store->findPage(self::USER_ID, 'not a page key'));
        self::assertSame([self::USER_ID], $this->marks->takeDirtyUsers(10));
    }

    public function testEvictUserDropsEveryPageAndMarksTheUserDirty(): void
    {
        $this->savePages([self::ALL_PAGE => self::PAGE, self::UNREAD_PAGE => self::PAGE]);
        $generation = $this->store->readGeneration(self::USER_ID);

        $this->invalidator->evictUser(self::USER_ID);

        self::assertNull($this->store->findPage(self::USER_ID, self::ALL_PAGE));
        self::assertNull($this->store->findPage(self::USER_ID, self::UNREAD_PAGE));
        self::assertSame($generation + 1, $this->store->readGeneration(self::USER_ID));
        self::assertSame([self::USER_ID], $this->marks->takeDirtyUsers(10));
    }

    public function testForgetUserDropsTheirPagesAndOpensWithoutMarkingThemDirty(): void
    {
        $this->opens->recordOpen(self::USER_ID, 'v=all;s=;t=;g=;n=');
        $this->savePages([self::ALL_PAGE => self::PAGE]);

        $this->invalidator->forgetUser(self::USER_ID);

        self::assertNull($this->store->findPage(self::USER_ID, self::ALL_PAGE));
        self::assertSame([], $this->opens->findOpenedViewKeys(self::USER_ID));
        self::assertSame([], $this->opens->findUsersWithOpens());
        self::assertSame([], $this->marks->takeDirtyUsers(10));
    }

    /**
     * @param array<string, string> $pages by page key
     */
    private function savePages(array $pages): void
    {
        $generation = $this->store->readGeneration(self::USER_ID);
        foreach ($pages as $pageKey => $pageJson) {
            self::assertTrue($this->store->savePageIfGeneration(self::USER_ID, $pageKey, $pageJson, $generation));
        }
    }
}
