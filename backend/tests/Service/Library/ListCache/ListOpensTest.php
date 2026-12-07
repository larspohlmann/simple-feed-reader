<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class ListOpensTest extends RedisListCacheTestCase
{
    private MockClock $clock;

    private ListPageStore $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-12-07T10:00:00Z');
    }

    public function testRecordOpenIsNewOnlyOnce(): void
    {
        $opens = $this->requireOpens();

        self::assertTrue($opens->recordOpen(1, 'all'));
        self::assertFalse($opens->recordOpen(1, 'all'));
        self::assertSame(['all'], $opens->findOpenedViewKeys(1));
        self::assertSame([1], $opens->findUsersWithOpens());
    }

    public function testOldOpensAndTheirPagesAreDropped(): void
    {
        $opens = $this->requireOpens();
        $opens->recordOpen(1, 'all');
        $this->pages->savePageIfGeneration(1, 'all|desc', 'page', $this->pages->readGeneration(1));
        $this->pages->savePageIfGeneration(1, 'all|asc', 'page', $this->pages->readGeneration(1));
        $this->clock->modify('+15 days');
        $opens->recordOpen(1, 'unread');

        self::assertSame(['unread'], $opens->findOpenedViewKeys(1));
        self::assertNull($this->pages->findPage(1, 'all|desc'));
        self::assertNull($this->pages->findPage(1, 'all|asc'));
        self::assertSame([1], $opens->findUsersWithOpens());
    }

    public function testUsersWithOnlyOldOpensAreTrimmed(): void
    {
        $opens = $this->requireOpens();
        $opens->recordOpen(1, 'all');
        $this->clock->modify('+15 days');

        self::assertSame([], $opens->findUsersWithOpens());
    }

    public function testFlushPagesKeepsOpens(): void
    {
        $opens = $this->requireOpens();
        $opens->recordOpen(1, 'all');
        $this->pages->savePageIfGeneration(1, 'all|desc', 'page', $this->pages->readGeneration(1));

        $this->pages->flushPages();

        self::assertNull($this->pages->findPage(1, 'all|desc'));
        self::assertSame(['all'], $opens->findOpenedViewKeys(1));
    }

    public function testUnconfiguredOpensRecordNothing(): void
    {
        $connection = new ListCacheConnection(
            new RedisConnectionFactory(''),
            new NullLogger(),
            $this->prefix(),
            'release',
        );
        $opens = new ListOpens($connection, new ListPageStore($connection), $this->clock);

        self::assertFalse($opens->recordOpen(1, 'all'));
        self::assertSame([], $opens->findOpenedViewKeys(1));
        self::assertSame([], $opens->findUsersWithOpens());
    }

    private function requireOpens(): ListOpens
    {
        $connection = $this->requireConnection();
        $this->pages = new ListPageStore($connection);

        return new ListOpens($connection, $this->pages, $this->clock);
    }
}
