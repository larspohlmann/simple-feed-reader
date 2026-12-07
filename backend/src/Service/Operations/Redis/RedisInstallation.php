<?php

declare(strict_types=1);

namespace App\Service\Operations\Redis;

use App\Service\Operations\Redis\Model\RedisChoice;

final readonly class RedisInstallation
{
    public function __construct(private string $redisEnabled)
    {
    }

    public function choice(): RedisChoice
    {
        return RedisChoice::fromEnvironment($this->redisEnabled);
    }
}
