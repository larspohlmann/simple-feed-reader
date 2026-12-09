<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Enum\ListCacheStore;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use App\Service\Operations\Settings\InstanceSettings;

final readonly class ListCacheStores
{
    public function __construct(
        private RedisConnectionFactory $redis,
        private InstanceSettings $settings,
    ) {
    }

    /**
     * @return list<ListCacheStore>
     */
    public function offeredStores(): array
    {
        $offered = [ListCacheStore::Off, ListCacheStore::Filesystem];
        if ($this->redis->isConfigured()) {
            $offered[] = ListCacheStore::Redis;
        }

        return $offered;
    }

    public function isOffered(ListCacheStore $store): bool
    {
        return \in_array($store, $this->offeredStores(), true);
    }

    public function storedStore(): ListCacheStore
    {
        return $this->settings->listCacheStore();
    }

    public function activeStore(): ListCacheStore
    {
        $stored = $this->storedStore();

        return $this->isOffered($stored) ? $stored : ListCacheStore::Off;
    }
}
