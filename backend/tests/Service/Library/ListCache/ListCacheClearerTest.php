<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\ListCacheClearer;
use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use Psr\Log\NullLogger;

final class ListCacheClearerTest extends RedisListCacheTestCase
{
    private const string PAGE_KEY = 'v=all;s=;t=;g=;n=|desc';

    public function testClearDropsEveryPage(): void
    {
        $store = new ListPageStore($this->requireConnection());
        $store->savePageIfGeneration(3, self::PAGE_KEY, 'page', $store->readGeneration(3));

        new ListCacheClearer($store)->clear('/unused');

        self::assertNull($store->findPage(3, self::PAGE_KEY));
    }

    public function testClearWithRedisUnreachableDoesNotThrow(): void
    {
        $connection = new ListCacheConnection(
            new RedisConnectionFactory('redis://127.0.0.1:1'),
            new NullLogger(),
            $this->prefix(),
            'release',
        );

        new ListCacheClearer(new ListPageStore($connection))->clear('/unused');

        self::assertFalse($connection->isAvailable());
    }
}
