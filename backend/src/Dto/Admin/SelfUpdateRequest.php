<?php

declare(strict_types=1);

namespace App\Dto\Admin;

use App\Service\Operations\SelfUpdate\Model\RedisDecision;

final readonly class SelfUpdateRequest
{
    public function __construct(public ?RedisDecision $redis = null)
    {
    }

    public function toRedisDecision(): ?RedisDecision
    {
        return $this->redis;
    }
}
