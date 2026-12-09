<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Enum\ListCacheStore;
use App\Tests\Support\ListCache\SwitchesListCache;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ListCacheStoresTest extends KernelTestCase
{
    use SwitchesListCache;

    public function testWithoutRedisOnlyOffAndFilesystemAreOffered(): void
    {
        self::assertSame(
            [ListCacheStore::Off, ListCacheStore::Filesystem],
            self::buildListCacheStores('')->offeredStores(),
        );
    }

    public function testWithRedisConfiguredRedisIsOfferedToo(): void
    {
        self::assertSame(
            [ListCacheStore::Off, ListCacheStore::Filesystem, ListCacheStore::Redis],
            self::buildListCacheStores('redis://127.0.0.1:1')->offeredStores(),
        );
    }

    public function testRedisIsOfferedOnlyWhenConfigured(): void
    {
        self::assertFalse(self::buildListCacheStores('')->isOffered(ListCacheStore::Redis));
        self::assertTrue(self::buildListCacheStores('')->isOffered(ListCacheStore::Filesystem));
        self::assertTrue(self::buildListCacheStores('redis://127.0.0.1:1')->isOffered(ListCacheStore::Redis));
    }

    public function testAStoredRedisWithoutRedisCountsAsOff(): void
    {
        self::storeListCacheStore(ListCacheStore::Redis);

        self::assertSame(ListCacheStore::Off, self::buildListCacheStores('')->activeStore());
    }

    public function testTheActiveStoreFollowsTheSetting(): void
    {
        $stores = self::buildListCacheStores('');

        self::storeListCacheStore(ListCacheStore::Filesystem);
        self::assertSame(ListCacheStore::Filesystem, $stores->activeStore());

        self::storeListCacheStore(ListCacheStore::Off);
        self::assertSame(ListCacheStore::Off, $stores->activeStore());
    }
}
