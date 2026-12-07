<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\EntryListPages\CachedEntryListPages;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;
use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListCacheSelector;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Tests\Support\ListCache\SwitchesListCache;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class ListCacheSelectorTest extends KernelTestCase
{
    use SwitchesListCache;

    private EntryListPagesInterface $plain;

    private CachedEntryListPages $cached;

    protected function setUp(): void
    {
        $this->plain = $this->createStub(EntryListPagesInterface::class);
        $connection = new ListCacheConnection(
            new RedisConnectionFactory(''),
            new NullLogger(),
            'selector-test:',
            'release',
        );
        $store = new ListPageStore($connection);
        $this->cached = new CachedEntryListPages(
            $this->plain,
            $store,
            new ListOpens($connection, $store, new MockClock()),
            new ListCacheMarks($connection),
            self::buildListCacheSwitch(''),
        );
    }

    public function testWithoutRedisHandsOutThePlainPages(): void
    {
        $selector = new ListCacheSelector(new RedisConnectionFactory(''));

        self::assertSame($this->plain, $selector->selectEntryListPages($this->plain, $this->cached));
    }

    public function testWithRedisConfiguredHandsOutTheCachedPages(): void
    {
        $selector = new ListCacheSelector(new RedisConnectionFactory('redis://127.0.0.1:1'));

        self::assertSame($this->cached, $selector->selectEntryListPages($this->plain, $this->cached));
    }
}
