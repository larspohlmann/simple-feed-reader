<?php

declare(strict_types=1);

namespace App\Service\Operations\Redis\Factory;

use App\Service\Operations\Redis\Exception\RedisNotConfiguredException;
use Symfony\Component\Cache\Adapter\RedisAdapter;

final readonly class RedisConnectionFactory
{
    private const float TIMEOUT_SECONDS = 1.0;

    public function __construct(private string $redisUrl)
    {
    }

    public function isConfigured(): bool
    {
        return '' !== trim($this->redisUrl);
    }

    /** The debug profiler builds every cache pool: connect on first use, and never when Redis is unconfigured. */
    public function buildPoolConnection(): \Redis
    {
        return $this->isConfigured() ? $this->createConnection(['lazy' => true]) : new \Redis();
    }

    public function buildConnection(): \Redis
    {
        if (!$this->isConfigured()) {
            throw new RedisNotConfiguredException('Redis is not configured.');
        }

        return $this->createConnection([]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function createConnection(array $options): \Redis
    {
        $connection = RedisAdapter::createConnection(trim($this->redisUrl), [
            'timeout' => self::TIMEOUT_SECONDS,
            'read_timeout' => self::TIMEOUT_SECONDS,
            ...$options,
        ]);
        \assert($connection instanceof \Redis);

        return $connection;
    }
}
