<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache\EntryListPages;

use App\Enum\EntryView;
use App\Pagination\EntryCursor;
use App\Repository\EntryQuery;
use App\Service\Library\ListCache\EntryListPages\CachedEntryListPages;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Tests\Service\Library\ListCache\RedisListCacheTestCase;
use Symfony\Component\Clock\MockClock;

final class CachedEntryListPagesTest extends RedisListCacheTestCase
{
    private const int USER_ID = 7;
    private const string PAGE = '{"entries":[],"nextCursor":null}';

    private ListCacheMarks $marks;

    public function testSecondCallIsServedFromRedis(): void
    {
        $inner = $this->createMock(EntryListPagesInterface::class);
        $inner->expects($this->once())->method('buildPageJson')->willReturn(self::PAGE);
        $pages = $this->requirePages($inner);
        $query = new EntryQuery(self::USER_ID, EntryView::Unread, limit: EntryQuery::MAX_LIMIT);

        $first = $pages->buildPageJson($query);

        self::assertSame($first, $pages->buildPageJson($query));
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
        $inner->expects($this->exactly(2 * \count($queries)))->method('buildPageJson')->willReturn(self::PAGE);
        $pages = $this->requirePages($inner);

        foreach ($queries as $query) {
            $pages->buildPageJson($query);
            $pages->buildPageJson($query);
        }

        self::assertSame([], $this->readStoredKeys());
    }

    public function testFirstOpenMarksUserDirty(): void
    {
        $inner = $this->createStub(EntryListPagesInterface::class);
        $inner->method('buildPageJson')->willReturn(self::PAGE);
        $pages = $this->requirePages($inner);
        $query = new EntryQuery(self::USER_ID, EntryView::All, tagId: 3, limit: EntryQuery::MAX_LIMIT);

        $pages->buildPageJson($query);
        self::assertSame([self::USER_ID], $this->marks->takeDirtyUsers(10));

        $pages->buildPageJson($query);
        self::assertSame([], $this->marks->takeDirtyUsers(10));
    }

    private function requirePages(EntryListPagesInterface $inner): CachedEntryListPages
    {
        $connection = $this->requireConnection();
        $store = new ListPageStore($connection);
        $this->marks = new ListCacheMarks($connection);

        return new CachedEntryListPages(
            $inner,
            $store,
            new ListOpens($connection, $store, new MockClock('2026-12-07T10:00:00Z')),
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
