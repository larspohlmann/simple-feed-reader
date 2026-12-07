<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

abstract class RedisListCacheTestCase extends TestCase
{
    protected function setUp(): void
    {
        $url = (string) getenv('REDIS_URL');
        if ('' === $url) {
            return;
        }

        $connection = (new RedisConnectionFactory($url))->buildConnection();
        $keys = $connection->keys($this->prefix() . '*');
        if (\is_array($keys) && [] !== $keys) {
            $connection->del($keys);
        }
    }

    protected function prefix(): string
    {
        return 'list-cache-test' . (getenv('TEST_TOKEN') ?: '') . ':';
    }

    protected function requireConnection(): ListCacheConnection
    {
        $url = (string) getenv('REDIS_URL');
        if ('' === $url) {
            self::markTestSkipped('REDIS_URL is empty on this leg; the list cache runs against Docker.');
        }

        return new ListCacheConnection(new RedisConnectionFactory($url), new NullLogger(), $this->prefix());
    }
}
