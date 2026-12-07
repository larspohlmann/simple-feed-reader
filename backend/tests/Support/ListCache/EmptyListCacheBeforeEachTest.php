<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Exception\InvalidArgumentException as CacheConnectionException;

final class EmptyListCacheBeforeEachTest implements PreparationStartedSubscriber
{
    private ?\Redis $connection = null;

    private bool $unreachable = false;

    public function notify(PreparationStarted $event): void
    {
        $url = (string) getenv('REDIS_URL');
        if ('' === $url || $this->unreachable) {
            return;
        }

        try {
            $this->connection ??= (new RedisConnectionFactory($url))->buildConnection();
            $keys = $this->connection->keys(ListCacheTestPrefix::build() . '*');
            if (\is_array($keys) && [] !== $keys) {
                $this->connection->del($keys);
            }
        } catch (\RedisException | CacheException | CacheConnectionException) {
            $this->unreachable = true;
            $this->connection = null;
        }
    }
}
