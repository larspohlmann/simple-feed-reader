<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Exception\InvalidArgumentException;

final class EmptyListCacheBeforeEach implements PreparationStartedSubscriber
{
    private const int SCAN_COUNT = 1000;

    private ?\Redis $redis = null;

    private bool $isUnreachable = false;

    public function notify(PreparationStarted $event): void
    {
        $factory = new RedisConnectionFactory((string) getenv('REDIS_URL'));
        if ($this->isUnreachable || !$factory->isConfigured()) {
            return;
        }

        try {
            $this->deleteListCacheKeys($this->redis ??= $factory->buildConnection());
        } catch (\RedisException | CacheException | InvalidArgumentException) {
            $this->isUnreachable = true;
        }
    }

    // The RedisAdapter stores every key as `{namespace}:{key}`.
    private function deleteListCacheKeys(\Redis $redis): void
    {
        $pattern = '*:' . ListCacheTestPrefix::build() . '*';
        $cursor = null;
        do {
            $keys = $redis->scan($cursor, $pattern, self::SCAN_COUNT);
            if (\is_array($keys) && $keys !== []) {
                $redis->del($keys);
            }
        } while ($cursor !== 0 && $cursor !== null);
    }
}
