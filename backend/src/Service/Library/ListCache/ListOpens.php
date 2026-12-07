<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use Psr\Clock\ClockInterface;

final readonly class ListOpens
{
    public const int MAX_OPENS_PER_USER = 40;

    private const int TTL_SECONDS = 1296000;
    private const int RETENTION_SECONDS = 1209600;

    public function __construct(
        private ListCacheConnection $connection,
        private ListPageStore $pages,
        private ClockInterface $clock,
    ) {
    }

    public function recordOpen(int $userId, string $viewKey): bool
    {
        $isNew = $this->connection->run(function (\Redis $redis) use ($userId, $viewKey): bool {
            $now = $this->clock->now()->getTimestamp();
            $added = $redis->zAdd($this->formatOpensKey($userId), $now, $viewKey);
            $redis->expire($this->formatOpensKey($userId), self::TTL_SECONDS);
            $redis->zAdd($this->formatUsersKey(), $now, (string) $userId);
            $redis->expire($this->formatUsersKey(), self::TTL_SECONDS);

            return 1 === $added;
        }, false);
        if ($isNew) {
            $this->dropOpensBeyondTheCap($userId);
        }

        return $isNew;
    }

    public function forgetUser(int $userId): void
    {
        $this->connection->run(function (\Redis $redis) use ($userId): bool {
            $redis->del($this->formatOpensKey($userId));
            $redis->zRem($this->formatUsersKey(), (string) $userId);

            return true;
        }, false);
    }

    /**
     * @return list<string>
     */
    public function findOpenedViewKeys(int $userId): array
    {
        $staleViewKeys = $this->connection->run(
            fn (\Redis $redis): array => $this->members(
                $redis->zRangeByScore($this->formatOpensKey($userId), '-inf', (string) $this->cutoff()),
            ),
            [],
        );
        foreach ($staleViewKeys as $viewKey) {
            $this->pages->deleteViewPages($userId, $viewKey);
        }

        return $this->connection->run(function (\Redis $redis) use ($userId, $staleViewKeys): array {
            if ([] !== $staleViewKeys) {
                $redis->zRem($this->formatOpensKey($userId), ...$staleViewKeys);
            }

            return $this->members($redis->zRange($this->formatOpensKey($userId), 0, -1));
        }, []);
    }

    /**
     * @return list<int>
     */
    public function findUsersWithOpens(): array
    {
        return $this->connection->run(function (\Redis $redis): array {
            $redis->zRemRangeByScore($this->formatUsersKey(), '-inf', (string) $this->cutoff());

            return array_map(intval(...), $this->members($redis->zRange($this->formatUsersKey(), 0, -1)));
        }, []);
    }

    private function dropOpensBeyondTheCap(int $userId): void
    {
        $droppedViewKeys = $this->connection->run(function (\Redis $redis) use ($userId): array {
            $viewKeys = $this->members(
                $redis->zRange($this->formatOpensKey($userId), 0, -(self::MAX_OPENS_PER_USER + 1)),
            );
            if ([] !== $viewKeys) {
                $redis->zRem($this->formatOpensKey($userId), ...$viewKeys);
            }

            return $viewKeys;
        }, []);
        foreach ($droppedViewKeys as $viewKey) {
            $this->pages->deleteViewPages($userId, $viewKey);
        }
    }

    /**
     * @return list<string>
     */
    private function members(mixed $members): array
    {
        return \is_array($members) ? array_values(array_filter($members, \is_string(...))) : [];
    }

    private function cutoff(): int
    {
        return $this->clock->now()->getTimestamp() - self::RETENTION_SECONDS;
    }

    private function formatOpensKey(int $userId): string
    {
        return $this->connection->formatKey('u:' . $userId . ':opens');
    }

    private function formatUsersKey(): string
    {
        return $this->connection->formatKey('users');
    }
}
