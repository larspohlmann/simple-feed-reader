<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Enum\ListOrder;

final readonly class ListPageStore
{
    private const int PAGE_TTL_SECONDS = 1296000;
    private const int SCAN_BATCH = 500;

    public function __construct(private ListCacheConnection $connection)
    {
    }

    public function isAvailable(): bool
    {
        return $this->connection->isAvailable();
    }

    public function findPage(int $userId, string $pageKey): ?string
    {
        $page = $this->connection->run(
            fn (\Redis $redis): mixed => $redis->get($this->pageKey($userId, $pageKey)),
            false,
        );

        return \is_string($page) ? $page : null;
    }

    public function readGeneration(int $userId): int
    {
        return $this->connection->run(
            fn (\Redis $redis): int => $this->readCounter($redis, $this->generationKey($userId)),
            0,
        );
    }

    public function savePageIfGeneration(int $userId, string $pageKey, string $pageJson, int $generation): bool
    {
        return $this->connection->run(function (\Redis $redis) use ($userId, $pageKey, $pageJson, $generation): bool {
            $redis->watch($this->generationKey($userId));
            if ($this->readCounter($redis, $this->generationKey($userId)) !== $generation) {
                $redis->unwatch();

                return false;
            }

            $transaction = $redis->multi();
            if (!$transaction instanceof \Redis) {
                $redis->unwatch();

                return false;
            }

            $result = $transaction
                ->set($this->pageKey($userId, $pageKey), $pageJson, ['EX' => self::PAGE_TTL_SECONDS])
                ->sAdd($this->pagesKey($userId), $pageKey)
                ->expire($this->pagesKey($userId), self::PAGE_TTL_SECONDS)
                ->exec();

            return false !== $result;
        }, false);
    }

    /**
     * @param \Closure(string, string): ?string $patch
     */
    public function patchPages(int $userId, \Closure $patch): void
    {
        $this->connection->run(function (\Redis $redis) use ($userId, $patch): bool {
            $redis->incr($this->generationKey($userId));
            foreach ($this->readPageKeys($redis, $userId) as $pageKey) {
                $this->patchPage($redis, $userId, $pageKey, $patch);
            }

            return true;
        }, false);
    }

    public function evictUser(int $userId): void
    {
        $this->connection->run(function (\Redis $redis) use ($userId): bool {
            $redis->incr($this->generationKey($userId));
            $keys = array_map(
                fn (string $pageKey): string => $this->pageKey($userId, $pageKey),
                $this->readPageKeys($redis, $userId),
            );
            $keys[] = $this->pagesKey($userId);
            $redis->del($keys);

            return true;
        }, false);
    }

    public function deleteViewPages(int $userId, string $viewKey): void
    {
        $pageKeys = array_map(
            static fn (ListOrder $order): string => $viewKey . '|' . $order->value,
            ListOrder::cases(),
        );
        $this->connection->run(function (\Redis $redis) use ($userId, $pageKeys): bool {
            $redis->del(array_map(fn (string $pageKey): string => $this->pageKey($userId, $pageKey), $pageKeys));
            $redis->sRem($this->pagesKey($userId), ...$pageKeys);

            return true;
        }, false);
    }

    public function flushPages(): void
    {
        $this->connection->run(function (\Redis $redis): bool {
            $cursor = null;
            do {
                $keys = $redis->scan($cursor, $this->connection->key('u:*:p:*'), self::SCAN_BATCH);
                if (\is_array($keys) && [] !== $keys) {
                    $redis->del($keys);
                }
            } while (0 !== $cursor && null !== $cursor);

            return true;
        }, false);
    }

    /**
     * @param \Closure(string, string): ?string $patch
     */
    private function patchPage(\Redis $redis, int $userId, string $pageKey, \Closure $patch): void
    {
        $key = $this->pageKey($userId, $pageKey);
        $redis->watch($key);
        $json = $redis->get($key);
        if (!\is_string($json)) {
            $redis->unwatch();
            $redis->sRem($this->pagesKey($userId), $pageKey);

            return;
        }

        $patched = $patch($pageKey, $json);
        $transaction = $redis->multi();
        if (!$transaction instanceof \Redis) {
            $redis->del($key);

            return;
        }

        if (null === $patched) {
            $transaction->del($key)->sRem($this->pagesKey($userId), $pageKey);
        } else {
            $transaction->set($key, $patched, ['EX' => self::PAGE_TTL_SECONDS]);
        }

        if (false === $transaction->exec()) {
            $redis->del($key);
        }
    }

    /**
     * @return list<string>
     */
    private function readPageKeys(\Redis $redis, int $userId): array
    {
        $pageKeys = $redis->sMembers($this->pagesKey($userId));

        return \is_array($pageKeys) ? array_values(array_filter($pageKeys, \is_string(...))) : [];
    }

    private function readCounter(\Redis $redis, string $key): int
    {
        $value = $redis->get($key);

        return \is_string($value) ? (int) $value : 0;
    }

    private function generationKey(int $userId): string
    {
        return $this->connection->key('u:' . $userId . ':gen');
    }

    private function pagesKey(int $userId): string
    {
        return $this->connection->key('u:' . $userId . ':pages');
    }

    private function pageKey(int $userId, string $pageKey): string
    {
        return $this->connection->key('u:' . $userId . ':p:' . $pageKey);
    }
}
