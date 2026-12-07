<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Enum\ListOrder;
use App\Service\Library\ListCache\Model\ListViewModel;

final readonly class ListPageStore
{
    private const int PAGE_TTL_SECONDS = 1296000;
    private const int SCAN_COUNT = 100;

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
            fn (\Redis $redis): mixed => $redis->get($this->formatPageKey($userId, $pageKey)),
            false,
        );

        return \is_string($page) ? $page : null;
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

            $transaction = $redis->multi();
            if (!$transaction instanceof \Redis) {
                $redis->unwatch();

                return false;
            }

            $result = $transaction
                ->set($this->formatPageKey($userId, $pageKey), $pageJson, ['EX' => self::PAGE_TTL_SECONDS])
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
            $redis->incr($this->formatGenerationKey($userId));
            $userPrefix = $this->formatPageKey($userId, '');
            foreach ($this->scanKeys($redis, $userPrefix . '*') as $key) {
                $this->patchPage($redis, $key, substr($key, \strlen($userPrefix)), $patch);
            }

            return true;
        }, false);
    }

    public function evictUser(int $userId): void
    {
        $this->connection->run(function (\Redis $redis) use ($userId): bool {
            $redis->incr($this->formatGenerationKey($userId));
            $this->deleteKeys($redis, $this->scanKeys($redis, $this->formatPageKey($userId, '*')));

            return true;
        }, false);
    }

    public function deleteViewPages(int $userId, string $viewKey): void
    {
        $keys = array_map(
            fn (ListOrder $order): string => $this->formatPageKey(
                $userId,
                ListViewModel::formatViewPageKey($viewKey, $order),
            ),
            ListOrder::cases(),
        );
        $this->connection->run(fn (\Redis $redis): mixed => $redis->del($keys), false);
    }

    public function flushPages(): void
    {
        $this->connection->run(function (\Redis $redis): bool {
            $this->deleteKeys($redis, $this->scanKeys($redis, $this->connection->formatKey('*:u:*:p:*')));

            return true;
        }, false);
    }

    /**
     * @param \Closure(string, string): ?string $patch
     */
    private function patchPage(\Redis $redis, string $key, string $pageKey, \Closure $patch): void
    {
        $redis->watch($key);
        $json = $redis->get($key);
        if (!\is_string($json)) {
            $redis->unwatch();

            return;
        }

        $patched = $patch($pageKey, $json);
        $transaction = $redis->multi();
        if (!$transaction instanceof \Redis) {
            $redis->del($key);

            return;
        }

        if (null === $patched) {
            $transaction->del($key);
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
    private function scanKeys(\Redis $redis, string $pattern): array
    {
        $keys = [];
        $cursor = null;
        do {
            $batch = $redis->scan($cursor, $pattern, self::SCAN_COUNT);
            if (\is_array($batch)) {
                array_push($keys, ...array_filter($batch, \is_string(...)));
            }
        } while (0 !== $cursor && null !== $cursor);

        return array_values(array_unique($keys));
    }

    /**
     * @param list<string> $keys
     */
    private function deleteKeys(\Redis $redis, array $keys): void
    {
        if ([] !== $keys) {
            $redis->del($keys);
        }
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

    private function formatPageKey(int $userId, string $pageKey): string
    {
        return $this->connection->formatReleaseKey('u:' . $userId . ':p:' . $pageKey);
    }
}
