<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use Psr\Log\NullLogger;

final class EmptyListCacheBeforeEachTest implements PreparationStartedSubscriber
{
    private const int SCAN_COUNT = 1000;

    private ?ListCacheConnection $connection = null;

    public function notify(PreparationStarted $event): void
    {
        $this->connection ??= new ListCacheConnection(
            new RedisConnectionFactory((string) getenv('REDIS_URL')),
            new NullLogger(),
            ListCacheTestPrefix::build(),
            'release',
        );
        $pattern = $this->connection->formatKey('*');
        $this->connection->run(static function (\Redis $redis) use ($pattern): bool {
            $cursor = null;
            do {
                $keys = ListCacheConnection::collectStrings($redis->scan($cursor, $pattern, self::SCAN_COUNT));
                if ([] !== $keys) {
                    $redis->del($keys);
                }
            } while (0 !== $cursor && null !== $cursor);

            return true;
        }, false);
    }
}
