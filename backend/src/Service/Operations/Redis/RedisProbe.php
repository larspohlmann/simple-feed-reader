<?php

declare(strict_types=1);

namespace App\Service\Operations\Redis;

use App\Service\Operations\Redis\Factory\RedisConnectionFactory;

final readonly class RedisProbe
{
    public function __construct(private RedisConnectionFactory $connections)
    {
    }

    public function isConfigured(): bool
    {
        return $this->connections->isConfigured();
    }

    public function findFailure(): ?string
    {
        if (!$this->isConfigured()) {
            return 'Redis is not configured.';
        }

        try {
            $this->connections->buildConnection()->ping();
        } catch (\Exception $exception) {
            return $exception->getMessage();
        }

        return null;
    }
}
