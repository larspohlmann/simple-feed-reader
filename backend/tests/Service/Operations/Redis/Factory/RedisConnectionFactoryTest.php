<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Redis\Factory;

use App\Service\Operations\Redis\Exception\RedisNotConfiguredException;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use PHPUnit\Framework\TestCase;

final class RedisConnectionFactoryTest extends TestCase
{
    public function testEmptyUrlThrows(): void
    {
        $this->expectException(RedisNotConfiguredException::class);

        (new RedisConnectionFactory('  '))->buildConnection();
    }

    public function testIsConfiguredOnlyForANonBlankUrl(): void
    {
        self::assertFalse((new RedisConnectionFactory(' '))->isConfigured());
        self::assertTrue((new RedisConnectionFactory('redis://redis:6379'))->isConfigured());
    }
}
