<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Enum\ListCacheStore;
use App\Service\Operations\Redis\Exception\RedisNotConfiguredException;
use Monolog\Attribute\WithMonologChannel;
use Psr\Cache\CacheItemInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Exception\InvalidArgumentException;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ResetInterface;

#[WithMonologChannel('cache')]
final class ListCachePool implements ResetInterface
{
    private const string REDIS_CONNECTION = 'redis_connection';

    /** @var array<string, AdapterInterface> */
    private array $pools = [];

    /** @var array<string, true> */
    private array $downStores = [];

    public function __construct(
        private readonly ListCacheStores $stores,
        #[AutowireLocator([
            'filesystem' => new Autowire(service: 'list_cache.filesystem'),
            'redis' => new Autowire(service: 'list_cache.redis'),
            self::REDIS_CONNECTION => new Autowire(service: 'list_cache.redis_connection'),
        ])]
        private readonly ContainerInterface $locator,
        private readonly LoggerInterface $logger,
        private readonly string $listCachePrefix,
    ) {
    }

    public function readItem(string $key): ?CacheItemInterface
    {
        return $this->findActivePool()?->getItem($key);
    }

    public function saveItem(CacheItemInterface $item): bool
    {
        $store = $this->stores->activeStore();
        $pool = $this->findPool($store);
        if (null === $pool) {
            return false;
        }

        if ($pool->save($item)) {
            return true;
        }

        $this->markDown($store, null);

        return false;
    }

    /**
     * @param list<string> $keys
     */
    public function deleteItems(array $keys): void
    {
        $this->findActivePool()?->deleteItems($keys);
    }

    public function isAvailable(): bool
    {
        return null !== $this->findPool($this->stores->activeStore());
    }

    public function findPruneablePool(): ?PruneableInterface
    {
        $pool = $this->findActivePool();

        return $pool instanceof PruneableInterface ? $pool : null;
    }

    public function clearStore(ListCacheStore $store): void
    {
        if (!\in_array($store, $this->stores->offeredStores(), true)) {
            return;
        }

        $pool = $this->findPool($store);
        if (null === $pool) {
            return;
        }

        try {
            $pool->clear($this->listCachePrefix);
        } catch (\RedisException | CacheException | InvalidArgumentException $exception) {
            $this->markDown($store, $exception);
        }
    }

    public function reset(): void
    {
        $this->pools = [];
        $this->downStores = [];
    }

    private function findActivePool(): ?AdapterInterface
    {
        return $this->findPool($this->stores->activeStore());
    }

    private function findPool(ListCacheStore $store): ?AdapterInterface
    {
        if (ListCacheStore::Off === $store || isset($this->downStores[$store->value])) {
            return null;
        }

        if (isset($this->pools[$store->value])) {
            return $this->pools[$store->value];
        }

        try {
            return $this->pools[$store->value] = $this->fetchPool($store);
        } catch (\RedisException | CacheException | InvalidArgumentException | RedisNotConfiguredException $exception) {
            $this->markDown($store, $exception);

            return null;
        }
    }

    private function fetchPool(ListCacheStore $store): AdapterInterface
    {
        $pool = $this->locator->get($store->value);
        \assert($pool instanceof AdapterInterface);
        if (ListCacheStore::Redis === $store) {
            $connection = $this->locator->get(self::REDIS_CONNECTION);
            \assert($connection instanceof \Redis);
            $connection->ping();
        }

        return $pool;
    }

    private function markDown(ListCacheStore $store, ?\Throwable $exception): void
    {
        $this->downStores[$store->value] = true;
        unset($this->pools[$store->value]);
        $this->logger->warning(
            'The list cache is unreachable; lists are served from the database.',
            null === $exception ? [] : ['exception' => $exception],
        );
    }
}
