<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Redis;

use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Service\Operations\Redis\RedisProbe;
use PHPUnit\Framework\TestCase;

final class RedisProbeTest extends TestCase
{
    public function testUnconfiguredNamesItself(): void
    {
        $probe = new RedisProbe(new RedisConnectionFactory(''));

        self::assertFalse($probe->isConfigured());
        self::assertStringContainsString('not configured', (string) $probe->findFailure());
    }

    public function testUnreachableServerReportsAFailure(): void
    {
        $probe = new RedisProbe(new RedisConnectionFactory('redis://127.0.0.1:1'));

        self::assertTrue($probe->isConfigured());
        self::assertNotNull($probe->findFailure());
    }

    public function testReachableWhenUrlIsSet(): void
    {
        $url = (string) getenv('REDIS_URL');
        if ('' === $url) {
            self::markTestSkipped('REDIS_URL is empty on this leg; the reachable probe runs against Docker.');
        }

        self::assertNull((new RedisProbe(new RedisConnectionFactory($url)))->findFailure());
    }
}
