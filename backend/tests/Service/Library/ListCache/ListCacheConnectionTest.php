<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Tests\Support\ListCache\SwitchesListCache;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ListCacheConnectionTest extends KernelTestCase
{
    use SwitchesListCache;

    public function testUnconfiguredConnectionIsUnavailableAndFallsBack(): void
    {
        $connection = new ListCacheConnection(new RedisConnectionFactory(''), new NullLogger(), 'p:', 'release');
        $store = self::buildListPageStore($connection, '');

        self::assertFalse($connection->isAvailable());
        self::assertSame('fallback', $connection->run(static fn (\Redis $redis): string => 'live', 'fallback'));
        self::assertNull($store->findPage(1, 'all|desc'));
        self::assertSame(0, $store->readGeneration(1));
        self::assertFalse($store->savePageIfGeneration(1, 'all|desc', '{}', 0));
    }

    public function testUnreachableRedisFallsBackAndTriesOnce(): void
    {
        $logger = new class extends AbstractLogger {
            public int $warnings = 0;

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ('warning' === $level) {
                    ++$this->warnings;
                }
            }
        };
        $connection = new ListCacheConnection(
            new RedisConnectionFactory('redis://127.0.0.1:1'),
            $logger,
            'p:',
            'release',
        );
        $store = self::buildListPageStore($connection, 'redis://127.0.0.1:1');

        self::assertTrue($connection->isAvailable());
        self::assertNull($store->findPage(1, 'all|desc'));
        self::assertNull($store->findPage(1, 'all|desc'));
        self::assertNull($store->findPage(1, 'all|desc'));
        self::assertSame(0, $store->readGeneration(1));
        self::assertFalse($connection->isAvailable());
        self::assertSame(1, $logger->warnings);

        $connection->reset();
        self::assertTrue($connection->isAvailable());
    }

    public function testKeysCarryThePrefix(): void
    {
        $connection = new ListCacheConnection(new RedisConnectionFactory(''), new NullLogger(), 'p:', 'release');

        self::assertSame('p:dirty', $connection->formatKey('dirty'));
    }
}
