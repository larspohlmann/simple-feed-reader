<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Enum\ListOrder;
use App\Service\Operations\Redis\Factory\RedisConnectionFactory;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Exception\InvalidArgumentException as CacheConnectionException;
use Symfony\Contracts\Service\ResetInterface;

final class ListPageStore implements ResetInterface
{
    private const int PAGE_TTL_SECONDS = 1296000;
    private const int OPEN_RETENTION_SECONDS = 1209600;
    private const int SCAN_BATCH = 500;

    private ?\Redis $connection = null;

    private bool $down = false;

    public function __construct(
        private readonly RedisConnectionFactory $connectionFactory,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
        private readonly string $listCachePrefix,
    ) {
    }

    public function isAvailable(): bool
    {
        return !$this->down && $this->connectionFactory->isConfigured();
    }

    public function reset(): void
    {
        $this->connection = null;
        $this->down = false;
    }

    public function findPage(int $userId, string $pageKey): ?string
    {
        $page = $this->guarded(fn (\Redis $redis): mixed => $redis->get($this->pageKey($userId, $pageKey)), false);

        return \is_string($page) ? $page : null;
    }

    public function readGeneration(int $userId): int
    {
        return $this->guarded(fn (\Redis $redis): int => $this->readCounter($redis, $this->generationKey($userId)), 0);
    }

    public function savePageIfGeneration(int $userId, string $pageKey, string $pageJson, int $generation): bool
    {
        return $this->guarded(function (\Redis $redis) use ($userId, $pageKey, $pageJson, $generation): bool {
            $redis->watch($this->generationKey($userId));
            if ($this->readCounter($redis, $this->generationKey($userId)) !== $generation) {
                $redis->unwatch();

                return false;
            }

            $result = $redis->multi()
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
        $this->guarded(function (\Redis $redis) use ($userId, $patch): bool {
            $redis->incr($this->generationKey($userId));
            foreach ($this->readPageKeys($redis, $userId) as $pageKey) {
                $this->patchPage($redis, $userId, $pageKey, $patch);
            }

            return true;
        }, false);
    }

    public function evictUser(int $userId): void
    {
        $this->guarded(function (\Redis $redis) use ($userId): bool {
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

    public function recordOpen(int $userId, string $viewKey): bool
    {
        return $this->guarded(function (\Redis $redis) use ($userId, $viewKey): bool {
            $now = $this->clock->now()->getTimestamp();
            $added = $redis->zAdd($this->opensKey($userId), $now, $viewKey);
            $redis->expire($this->opensKey($userId), self::PAGE_TTL_SECONDS);
            $redis->zAdd($this->key('users'), $now, (string) $userId);
            $redis->expire($this->key('users'), self::PAGE_TTL_SECONDS);

            return 1 === $added;
        }, false);
    }

    /**
     * @return list<string>
     */
    public function findOpenedViewKeys(int $userId): array
    {
        return $this->guarded(function (\Redis $redis) use ($userId): array {
            $this->dropStaleOpens($redis, $userId);

            return $this->toStrings($redis->zRange($this->opensKey($userId), 0, -1));
        }, []);
    }

    /**
     * @return list<int>
     */
    public function findUsersWithOpens(): array
    {
        return $this->guarded(function (\Redis $redis): array {
            $redis->zRemRangeByScore($this->key('users'), '-inf', (string) $this->openCutoff());

            return array_map(intval(...), $this->toStrings($redis->zRange($this->key('users'), 0, -1)));
        }, []);
    }

    public function markUserDirty(int $userId): void
    {
        $this->guarded(fn (\Redis $redis): mixed => $redis->sAdd($this->key('dirty'), (string) $userId), false);
    }

    /**
     * @return list<int>
     */
    public function takeDirtyUsers(int $limit): array
    {
        return $this->guarded(function (\Redis $redis) use ($limit): array {

            return array_map(intval(...), $this->toStrings($redis->sPop($this->key('dirty'), $limit)));
        }, []);
    }

    public function markContentChanged(): void
    {
        $this->guarded(
            fn (\Redis $redis): mixed => $redis->set($this->key('content'), '1', ['EX' => self::PAGE_TTL_SECONDS]),
            false,
        );
    }

    public function takeContentChanged(): bool
    {
        return $this->guarded(fn (\Redis $redis): bool => \is_string($redis->getDel($this->key('content'))), false);
    }

    public function flushPages(): void
    {
        $this->guarded(function (\Redis $redis): bool {
            $cursor = null;
            do {
                $keys = $redis->scan($cursor, $this->key('u:*:p:*'), self::SCAN_BATCH);
                if (\is_array($keys) && [] !== $keys) {
                    $redis->del($keys);
                }
            } while (0 !== $cursor && null !== $cursor);

            return true;
        }, false);
    }

    /**
     * @template Result
     *
     * @param \Closure(\Redis): Result $operation
     * @param Result                   $fallback
     *
     * @return Result
     */
    private function guarded(\Closure $operation, mixed $fallback): mixed
    {
        if (!$this->isAvailable()) {
            return $fallback;
        }

        try {
            return $operation($this->connection ??= $this->connectionFactory->buildConnection());
        } catch (\RedisException | CacheException | CacheConnectionException $exception) {
            $this->down = true;
            $this->connection = null;
            $this->logger->warning(
                'The list cache is unreachable; lists are served from the database.',
                ['exception' => $exception],
            );

            return $fallback;
        }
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
        if (null === $patched) {
            $transaction->del($key)->sRem($this->pagesKey($userId), $pageKey);
        } else {
            $transaction->set($key, $patched, ['EX' => self::PAGE_TTL_SECONDS]);
        }

        if (false === $transaction->exec()) {
            $redis->del($key);
        }
    }

    private function dropStaleOpens(\Redis $redis, int $userId): void
    {
        $staleViewKeys = $this->toStrings(
            $redis->zRangeByScore($this->opensKey($userId), '-inf', (string) $this->openCutoff()),
        );
        if ([] === $staleViewKeys) {
            return;
        }

        $pageKeys = [];
        foreach ($staleViewKeys as $viewKey) {
            foreach (ListOrder::cases() as $order) {
                $pageKeys[] = $viewKey . '|' . $order->value;
            }
        }

        $redis->del(array_map(fn (string $pageKey): string => $this->pageKey($userId, $pageKey), $pageKeys));
        $redis->sRem($this->pagesKey($userId), ...$pageKeys);
        $redis->zRem($this->opensKey($userId), ...$staleViewKeys);
    }

    /**
     * @return list<string>
     */
    private function readPageKeys(\Redis $redis, int $userId): array
    {
        return $this->toStrings($redis->sMembers($this->pagesKey($userId)));
    }

    private function readCounter(\Redis $redis, string $key): int
    {
        $value = $redis->get($key);

        return \is_string($value) ? (int) $value : 0;
    }

    /**
     * @return list<string>
     */
    private function toStrings(mixed $members): array
    {
        if (!\is_array($members)) {
            return [];
        }

        return array_values(array_filter($members, \is_string(...)));
    }

    private function openCutoff(): int
    {
        return $this->clock->now()->getTimestamp() - self::OPEN_RETENTION_SECONDS;
    }

    private function key(string $name): string
    {
        return $this->listCachePrefix . $name;
    }

    private function generationKey(int $userId): string
    {
        return $this->key('u:' . $userId . ':gen');
    }

    private function pagesKey(int $userId): string
    {
        return $this->key('u:' . $userId . ':pages');
    }

    private function opensKey(int $userId): string
    {
        return $this->key('u:' . $userId . ':opens');
    }

    private function pageKey(int $userId, string $pageKey): string
    {
        return $this->key('u:' . $userId . ':p:' . $pageKey);
    }
}
