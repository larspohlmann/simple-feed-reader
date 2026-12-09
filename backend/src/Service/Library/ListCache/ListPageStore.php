<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Enum\ListCacheStore;
use App\Enum\ListOrder;
use App\Service\Library\ListCache\Model\ListPageTimesModel;
use App\Service\Library\ListCache\Model\ListViewModel;
use Psr\Clock\ClockInterface;

final readonly class ListPageStore
{
    private const int SCAN_COUNT = 1000;

    public function __construct(
        private ListCacheConnection $connection,
        private ListCacheStores $stores,
        private ClockInterface $clock,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->connection->isAvailable() && ListCacheStore::Redis === $this->stores->activeStore();
    }

    public function findPage(int $userId, string $pageKey): ?string
    {
        $page = $this->connection->run(
            fn (\Redis $redis): mixed => $redis->get($this->formatPageKey($userId, $pageKey)),
            false,
        );

        return \is_string($page) ? $page : null;
    }

    public function findPageTimes(int $userId, string $pageKey): ?ListPageTimesModel
    {
        $replies = $this->connection->run(function (\Redis $redis) use ($userId, $pageKey): mixed {
            $pipeline = $redis->multi(\Redis::PIPELINE);
            if (!$pipeline instanceof \Redis) {
                return null;
            }

            $pipeline->ttl($this->formatPageKey($userId, $pageKey));
            $pipeline->get($this->formatBuiltKey($userId, $pageKey));

            return $pipeline->exec();
        }, null);
        if (!\is_array($replies)) {
            return null;
        }

        $remaining = $replies[0] ?? -2;
        if (!\is_int($remaining) || $remaining < 0) {
            return null;
        }

        $builtAt = $replies[1] ?? null;
        $now = $this->clock->now()->getTimestamp();

        return new ListPageTimesModel(
            \is_string($builtAt) ? $this->buildUtcTime((int) $builtAt) : null,
            $this->buildUtcTime($now - (ListCacheConnection::TTL_SECONDS - $remaining)),
        );
    }

    public function readGeneration(int $userId): int
    {
        return $this->connection->run(
            fn (\Redis $redis): int => $this->readCounter($redis, $this->formatGenerationKey($userId)),
            0,
        );
    }

    public function advanceGeneration(int $userId): int
    {
        return $this->connection->run(function (\Redis $redis) use ($userId): int {
            $generation = $redis->incr($this->formatGenerationKey($userId));

            return \is_int($generation) ? $generation : 0;
        }, 0);
    }

    public function savePageIfGeneration(int $userId, string $pageKey, string $pageJson, int $generation): bool
    {
        return $this->connection->run(function (\Redis $redis) use ($userId, $pageKey, $pageJson, $generation): bool {
            $redis->watch($this->formatGenerationKey($userId));
            if ($this->readCounter($redis, $this->formatGenerationKey($userId)) !== $generation) {
                $redis->unwatch();

                return false;
            }

            return $this->commitWatched(
                $redis,
                fn (\Redis $transaction) => $this->queuePageWrite($transaction, $userId, $pageKey, $pageJson),
            );
        }, false);
    }

    /**
     * @param \Closure(string, string): ?string $patch
     */
    public function patchPages(int $userId, \Closure $patch): void
    {
        $this->connection->run(function (\Redis $redis) use ($userId, $patch): bool {
            $redis->incr($this->formatGenerationKey($userId));
            $userPrefix = $this->formatPageKey($userId, '');
            foreach ($this->scanKeys($redis, $userPrefix . '*') as $key) {
                $this->patchPage($redis, $userId, substr($key, \strlen($userPrefix)), $patch);
            }

            return true;
        }, false);
    }

    public function evictUser(int $userId): void
    {
        $this->connection->run(function (\Redis $redis) use ($userId): bool {
            $redis->incr($this->formatGenerationKey($userId));
            $this->deletePagesWithBuiltKeys($redis, $this->formatPageKey($userId, '*'));

            return true;
        }, false);
    }

    /**
     * @param list<string> $viewKeys
     */
    public function deleteViewPages(int $userId, array $viewKeys): void
    {
        $keys = [];
        foreach ($viewKeys as $viewKey) {
            foreach (ListOrder::cases() as $order) {
                $pageKey = ListViewModel::formatViewPageKey($viewKey, $order);
                $keys[] = $this->formatPageKey($userId, $pageKey);
                $keys[] = $this->formatBuiltKey($userId, $pageKey);
            }
        }
        if ([] === $keys) {
            return;
        }

        $this->connection->run(function (\Redis $redis) use ($userId, $keys): bool {
            $redis->incr($this->formatGenerationKey($userId));
            $redis->del($keys);

            return true;
        }, false);
    }

    public function flushPages(): void
    {
        $this->connection->run(function (\Redis $redis): bool {
            $this->deletePagesWithBuiltKeys($redis, $this->connection->formatKey('*:u:*:p:*'));

            return true;
        }, false);
    }

    /**
     * @param \Closure(string, string): ?string $patch
     */
    private function patchPage(\Redis $redis, int $userId, string $pageKey, \Closure $patch): void
    {
        $key = $this->formatPageKey($userId, $pageKey);
        $builtKey = $this->formatBuiltKey($userId, $pageKey);
        $redis->watch($key);
        $json = $redis->get($key);
        if (!\is_string($json)) {
            $redis->unwatch();

            return;
        }

        $patched = $patch($pageKey, $json);
        $isCommitted = $this->commitWatched(
            $redis,
            static function (\Redis $transaction) use ($key, $builtKey, $patched): void {
                if (null === $patched) {
                    $transaction->del([$key, $builtKey]);

                    return;
                }

                $transaction->set($key, $patched, ['EX' => ListCacheConnection::TTL_SECONDS]);
                $transaction->expire($builtKey, ListCacheConnection::TTL_SECONDS);
            },
        );
        if (!$isCommitted) {
            $redis->del([$key, $builtKey]);
        }
    }

    /**
     * @param \Closure(\Redis): mixed $queueWrites
     */
    private function commitWatched(\Redis $redis, \Closure $queueWrites): bool
    {
        $transaction = $redis->multi();
        if (!$transaction instanceof \Redis) {
            $redis->unwatch();

            return false;
        }

        $queueWrites($transaction);

        return false !== $transaction->exec();
    }

    private function deletePagesWithBuiltKeys(\Redis $redis, string $pagePattern): void
    {
        foreach (array_chunk($this->scanKeys($redis, $pagePattern), self::SCAN_COUNT) as $pageKeys) {
            $redis->del([...$pageKeys, ...array_map($this->deriveBuiltKey(...), $pageKeys)]);
        }
    }

    private function deriveBuiltKey(string $pageKey): string
    {
        return preg_replace('/:u:(\d+):p:/', ':u:$1:b:', $pageKey, 1) ?? $pageKey;
    }

    /**
     * @return list<string>
     */
    private function scanKeys(\Redis $redis, string $pattern): array
    {
        $keys = [];
        $cursor = null;
        do {
            $batch = $redis->scan($cursor, $pattern, self::SCAN_COUNT);
            array_push($keys, ...ListCacheConnection::collectStrings($batch));
        } while (0 !== $cursor && null !== $cursor);

        return array_values(array_unique($keys));
    }

    private function readCounter(\Redis $redis, string $key): int
    {
        $value = $redis->get($key);

        return \is_string($value) ? (int) $value : 0;
    }

    private function formatGenerationKey(int $userId): string
    {
        return $this->connection->formatKey('u:' . $userId . ':gen');
    }

    private function queuePageWrite(\Redis $transaction, int $userId, string $pageKey, string $pageJson): void
    {
        $expiry = ['EX' => ListCacheConnection::TTL_SECONDS];
        $transaction->set($this->formatPageKey($userId, $pageKey), $pageJson, $expiry);
        $transaction->set(
            $this->formatBuiltKey($userId, $pageKey),
            (string) $this->clock->now()->getTimestamp(),
            $expiry,
        );
    }

    private function buildUtcTime(int $timestamp): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $timestamp);
    }

    private function formatBuiltKey(int $userId, string $pageKey): string
    {
        return $this->connection->formatReleaseKey('u:' . $userId . ':b:' . $pageKey);
    }

    private function formatPageKey(int $userId, string $pageKey): string
    {
        return $this->connection->formatReleaseKey('u:' . $userId . ':p:' . $pageKey);
    }
}
