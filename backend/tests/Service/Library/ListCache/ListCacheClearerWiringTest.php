<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\ListPageStore;
use App\Tests\Support\ListCache\RequiresListCacheRedis;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\CacheClearer\CacheClearerInterface;

final class ListCacheClearerWiringTest extends KernelTestCase
{
    use RequiresListCacheRedis;

    private const string PAGE_KEY = 'v=all;s=;t=;g=;n=|desc';

    public function testCacheClearDropsEveryPage(): void
    {
        self::requireRedisUrl();
        $store = self::getContainer()->get(ListPageStore::class);
        self::assertInstanceOf(ListPageStore::class, $store);
        $store->savePageIfGeneration(3, self::PAGE_KEY, 'page', $store->readGeneration(3));
        $cacheClearer = self::getContainer()->get('cache_clearer');
        self::assertInstanceOf(CacheClearerInterface::class, $cacheClearer);

        $cacheClearer->clear(sys_get_temp_dir());

        self::assertNull($store->findPage(3, self::PAGE_KEY));
    }
}
