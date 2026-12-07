<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Tests\Support\ListCache\ListCacheTestPrefix;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

abstract class RedisListCacheTestCase extends TestCase
{
    protected function prefix(): string
    {
        return ListCacheTestPrefix::build();
    }

    protected function requireConnection(string $release = 'release'): ListCacheConnection
    {
        $url = (string) getenv('REDIS_URL');
        if ('' === $url) {
            self::markTestSkipped('REDIS_URL is empty on this leg; the list cache runs against Docker.');
        }

        return new ListCacheConnection(new RedisConnectionFactory($url), new NullLogger(), $this->prefix(), $release);
    }
}
