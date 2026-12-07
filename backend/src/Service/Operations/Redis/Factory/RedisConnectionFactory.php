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

    public function buildConnection(): \Redis
    {
        if (!$this->isConfigured()) {
            throw new RedisNotConfiguredException('Redis is not configured.');
        }

        $connection = RedisAdapter::createConnection(trim($this->redisUrl), [
            'timeout' => self::TIMEOUT_SECONDS,
            'read_timeout' => self::TIMEOUT_SECONDS,
        ]);
        \assert($connection instanceof \Redis);

        return $connection;
    }
}
