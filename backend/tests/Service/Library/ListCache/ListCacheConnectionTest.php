<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Service\Library\ListCache\ListCacheConnection;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ListCacheConnectionTest extends KernelTestCase
{
    public function testUnconfiguredConnectionIsUnavailableAndFallsBack(): void
    {
        $connection = new ListCacheConnection(new RedisConnectionFactory(''), new NullLogger(), 'p:', 'release');

        self::assertFalse($connection->isAvailable());
        self::assertSame('fallback', $connection->run(static fn (\Redis $redis): string => 'live', 'fallback'));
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
        $readKey = static fn (\Redis $redis): mixed => $redis->get('p:key');

        self::assertTrue($connection->isAvailable());
        self::assertFalse($connection->run($readKey, false));
        self::assertFalse($connection->run($readKey, false));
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
