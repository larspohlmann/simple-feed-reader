<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use Psr\Cache\CacheItemInterface;
use Psr\Clock\ClockInterface;

final readonly class ListOpens
{
    public const int MAX_OPENS_PER_USER = 40;

    public const int RETENTION_SECONDS = 1209600;

    public const int REWRITE_AFTER_SECONDS = 3600;

    private const string USERS = 'users';

    public function __construct(
        private ListCachePool $pool,
        private ListCacheKeys $keys,
        private ListPageStore $pages,
        private ClockInterface $clock,
    ) {
    }

    public function recordOpen(int $userId, string $viewKey): bool
    {
        $item = $this->pool->readItem($this->keys->formatOpensKey($userId));
        if ($item === null) {
            return false;
        }

        $opens = self::collectOpens($item->get());
        $lastOpen = $opens[$viewKey] ?? null;
        $now = $this->clock->now()->getTimestamp();
        if ($lastOpen !== null && !self::isDueForRewrite($lastOpen, $now)) {
            return false;
        }

        $opens[$viewKey] = $now;
        $this->saveOpens($userId, $item, $opens);
        $this->registerUser($userId, $now);

        return $lastOpen === null;
    }

    /**
     * @return list<string>
     */
    public function findOpenedViewKeys(int $userId): array
    {
        $item = $this->pool->readItem($this->keys->formatOpensKey($userId));
        if ($item === null) {
            return [];
        }

        $opens = self::collectOpens($item->get());
        $kept = $this->keepRecentOpens($opens);
        if (\count($kept) !== \count($opens)) {
            $this->saveOpens($userId, $item, $opens);
        }

        return array_keys($kept);
    }

    /**
     * @return list<int>
     */
    public function findUsersWithOpens(): array
    {
        $users = self::collectUsers($this->pool->readItem($this->keys->formatKey(self::USERS))?->get());

        return array_keys($this->keepSince($users, $this->cutoff()));
    }

    public function forgetUser(int $userId): void
    {
        $opensKey = $this->keys->formatOpensKey($userId);
        $opens = self::collectOpens($this->pool->readItem($opensKey)?->get());
        $this->pages->deleteViewPages($userId, array_keys($opens));
        $this->pool->deleteItems([$opensKey]);

        $item = $this->pool->readItem($this->keys->formatKey(self::USERS));
        if ($item === null) {
            return;
        }

        $users = self::collectUsers($item->get());
        if (isset($users[$userId])) {
            unset($users[$userId]);
            $this->saveItem($item, $users);
        }
    }

    /**
     * @param array<string, int> $opens
     */
    private function saveOpens(int $userId, CacheItemInterface $item, array $opens): void
    {
        $kept = $this->keepRecentOpens($opens);
        $this->pages->deleteViewPages($userId, array_keys(array_diff_key($opens, $kept)));
        $this->saveItem($item, $kept);
    }

    private function registerUser(int $userId, int $now): void
    {
        $item = $this->pool->readItem($this->keys->formatKey(self::USERS));
        if ($item === null) {
            return;
        }

        $users = self::collectUsers($item->get());
        $lastOpen = $users[$userId] ?? null;
        if ($lastOpen !== null && !self::isDueForRewrite($lastOpen, $now)) {
            return;
        }

        $users[$userId] = $now;
        $this->saveItem($item, $this->keepSince($users, $this->cutoff()));
    }

    /**
     * @param array<string, int> $opens
     *
     * @return array<string, int> the newest opens within the retention, newest first
     */
    private function keepRecentOpens(array $opens): array
    {
        $recent = $this->keepSince($opens, $this->cutoff());
        arsort($recent);

        return \array_slice($recent, 0, self::MAX_OPENS_PER_USER, true);
    }

    /**
     * @template Key of array-key
     *
     * @param array<Key, int> $times
     *
     * @return array<Key, int>
     */
    private function keepSince(array $times, int $cutoff): array
    {
        return array_filter($times, static fn (int $time): bool => $time > $cutoff);
    }

    /**
     * @param array<array-key, int> $value
     */
    private function saveItem(CacheItemInterface $item, array $value): void
    {
        $this->pool->saveItem($item->set($value)->expiresAfter(ListPageStore::PAGE_TTL_SECONDS));
    }

    private function cutoff(): int
    {
        return $this->clock->now()->getTimestamp() - self::RETENTION_SECONDS;
    }

    private static function isDueForRewrite(int $lastOpen, int $now): bool
    {
        return $now - $lastOpen > self::REWRITE_AFTER_SECONDS;
    }

    /**
     * @return array<string, int>
     */
    private static function collectOpens(mixed $value): array
    {
        $opens = [];
        foreach (\is_array($value) ? $value : [] as $viewKey => $time) {
            if (\is_string($viewKey) && \is_int($time)) {
                $opens[$viewKey] = $time;
            }
        }

        return $opens;
    }

    /**
     * @return array<int, int>
     */
    private static function collectUsers(mixed $value): array
    {
        $users = [];
        foreach (\is_array($value) ? $value : [] as $userId => $time) {
            if (\is_int($userId) && \is_int($time)) {
                $users[$userId] = $time;
            }
        }

        return $users;
    }
}
