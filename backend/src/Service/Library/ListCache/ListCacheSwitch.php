<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Service\Operations\Settings\InstanceSettings;

final readonly class ListCacheSwitch
{
    public function __construct(
        private RedisConnectionFactory $redis,
        private InstanceSettings $settings,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->redis->isConfigured();
    }

    public function isOn(): bool
    {
        return $this->isAvailable() && $this->settings->listCacheEnabled();
    }
}
