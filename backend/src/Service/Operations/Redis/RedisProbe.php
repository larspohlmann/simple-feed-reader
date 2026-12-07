<?php

declare(strict_types=1);

namespace App\Service\Operations\Redis;

use App\Service\Operations\Redis\Factory\RedisConnectionFactory;

final readonly class RedisProbe
{
    public function __construct(private RedisConnectionFactory $connectionFactory)
    {
    }

    public function isConfigured(): bool
    {
        return $this->connectionFactory->isConfigured();
    }

    public function findFailure(): ?string
    {
        if (!$this->isConfigured()) {
            return 'Redis is not configured.';
        }

        try {
            $this->connectionFactory->buildConnection()->ping();
        } catch (\Exception $exception) {
            return $exception->getMessage();
        }

        return null;
    }
}
