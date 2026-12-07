<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use Psr\Clock\ClockInterface;

final readonly class ListOpens
{
    public const int MAX_OPENS_PER_USER = 40;

    private const int RETENTION_SECONDS = 1209600;

    public function __construct(
        private ListCacheConnection $connection,
        private ListPageStore $pages,
        private ClockInterface $clock,
    ) {
    }

    public function recordOpen(int $userId, string $viewKey): bool
    {
        $replies = $this->connection->run(function (\Redis $redis) use ($userId, $viewKey): mixed {
            $now = $this->clock->now()->getTimestamp();
            $pipeline = $redis->pipeline();
            if (!$pipeline instanceof \Redis) {
                return [];
            }

            $pipeline->zAdd($this->formatOpensKey($userId), $now, $viewKey);
            $pipeline->expire($this->formatOpensKey($userId), ListCacheConnection::TTL_SECONDS);
            $pipeline->zAdd($this->formatUsersKey(), $now, (string) $userId);
            $pipeline->expire($this->formatUsersKey(), ListCacheConnection::TTL_SECONDS);
            $pipeline->zRange($this->formatOpensKey($userId), 0, -(self::MAX_OPENS_PER_USER + 1));

            return $pipeline->exec();
        }, []);
        $isNew = \is_array($replies) && 1 === ($replies[0] ?? null);
        if ($isNew) {
            $this->dropOpens($userId, ListCacheConnection::collectStrings($replies[4] ?? null));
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
            fn (\Redis $redis): array => ListCacheConnection::collectStrings(
                $redis->zRangeByScore($this->formatOpensKey($userId), '-inf', (string) $this->cutoff()),
            ),
            [],
        );
        $this->dropOpens($userId, $staleViewKeys);

        return $this->connection->run(
            fn (\Redis $redis): array => ListCacheConnection::collectStrings(
                $redis->zRange($this->formatOpensKey($userId), 0, -1),
            ),
            [],
        );
    }

    /**
     * @return list<int>
     */
    public function findUsersWithOpens(): array
    {
        return $this->connection->run(function (\Redis $redis): array {
            $redis->zRemRangeByScore($this->formatUsersKey(), '-inf', (string) $this->cutoff());
            $userIds = ListCacheConnection::collectStrings($redis->zRange($this->formatUsersKey(), 0, -1));

            return array_map(intval(...), $userIds);
        }, []);
    }

    /**
     * @param list<string> $viewKeys
     */
    private function dropOpens(int $userId, array $viewKeys): void
    {
        if ([] === $viewKeys) {
            return;
        }

        $this->connection->run(
            fn (\Redis $redis): mixed => $redis->zRem($this->formatOpensKey($userId), ...$viewKeys),
            false,
        );
        $this->pages->deleteViewPages($userId, $viewKeys);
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
