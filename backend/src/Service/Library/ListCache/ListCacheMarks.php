<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use Symfony\Component\Uid\Uuid;

final readonly class ListCacheMarks
{
    public function __construct(
        private ListCachePool $pool,
        private ListCacheKeys $keys,
    ) {
    }

    public function markUserDirty(int $userId): void
    {
        $this->markUsersDirty([$userId]);
    }

    /**
     * @param list<int> $userIds
     */
    public function markUsersDirty(array $userIds): void
    {
        $dirty = self::collectUserIds($this->pool->findValue($this->keys->dirtyKey()));
        if (array_diff($userIds, $dirty) === []) {
            return;
        }

        $this->saveDirty(array_values(array_unique([...$dirty, ...$userIds])));
    }

    /**
     * @return list<int>
     */
    public function takeDirtyUsers(): array
    {
        $dirty = self::collectUserIds($this->pool->findValue($this->keys->dirtyKey()));
        if ($dirty !== []) {
            $this->saveDirty([]);
        }

        return $dirty;
    }

    public function markContentChanged(): void
    {
        $this->pool->saveValue($this->keys->contentKey(), Uuid::v4()->toRfc4122(), ListCachePool::LIFETIME_SECONDS);
    }

    public function findUnseenContentToken(): ?string
    {
        $token = $this->pool->findValue($this->keys->contentKey());
        if (!\is_string($token)) {
            return null;
        }

        return $token === $this->pool->findValue($this->keys->contentSeenKey()) ? null : $token;
    }

    public function recordContentSeen(string $token): void
    {
        $this->pool->saveValue($this->keys->contentSeenKey(), $token, ListCachePool::LIFETIME_SECONDS);
    }

    /**
     * @param list<int> $userIds
     */
    private function saveDirty(array $userIds): void
    {
        $this->pool->saveValue($this->keys->dirtyKey(), $userIds, ListCachePool::LIFETIME_SECONDS);
    }

    /**
     * @return list<int>
     */
    private static function collectUserIds(mixed $value): array
    {
        return \is_array($value) ? array_values(array_filter($value, \is_int(...))) : [];
    }
}
