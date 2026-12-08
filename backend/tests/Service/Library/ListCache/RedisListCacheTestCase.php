<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Tests\Support\ListCache\ListCacheTestPrefix;
use App\Tests\Support\ListCache\RequiresListCacheRedis;
use App\Tests\Support\ListCache\SwitchesListCache;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

abstract class RedisListCacheTestCase extends KernelTestCase
{
    use RequiresListCacheRedis;
    use SwitchesListCache;

    protected const string CLOCK_START = '2026-12-07T10:00:00Z';

    protected function prefix(): string
    {
        return ListCacheTestPrefix::build();
    }

    protected function requireConnection(string $release = 'release'): ListCacheConnection
    {
        return new ListCacheConnection(
            new RedisConnectionFactory(self::requireRedisUrl()),
            new NullLogger(),
            $this->prefix(),
            $release,
        );
    }

    protected function buildStore(MockClock $clock = new MockClock(self::CLOCK_START)): ListPageStore
    {
        return self::buildListPageStore($this->requireConnection(), self::requireRedisUrl(), $clock);
    }

    protected function buildOpens(ListPageStore $store, MockClock $clock = new MockClock(self::CLOCK_START)): ListOpens
    {
        return new ListOpens($this->requireConnection(), $store, $clock);
    }

    protected function buildMarks(): ListCacheMarks
    {
        return new ListCacheMarks($this->requireConnection());
    }
}
