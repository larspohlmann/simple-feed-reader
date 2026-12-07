<?php

declare(strict_types=1);

namespace App\Dto\Admin;

use App\Service\Operations\SelfUpdate\Model\RedisDecision;

final readonly class ConfigureRedisRequest
{
    public function __construct(public RedisDecision $redis)
    {
    }

    public function toRedisDecision(): RedisDecision
    {
        return $this->redis;
    }
}
