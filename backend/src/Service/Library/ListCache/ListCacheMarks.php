<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use Psr\Cache\CacheItemInterface;
use Symfony\Component\Uid\Uuid;

final readonly class ListCacheMarks
{
    private const string DIRTY = 'dirty';

    private const string CONTENT = 'content';

    private const string CONTENT_SEEN = 'content-seen';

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
        if ($userIds === []) {
            return;
        }

        $item = $this->pool->readItem($this->keys->formatKey(self::DIRTY));
        if ($item === null) {
            return;
        }

        $this->saveItem($item, array_values(array_unique([...self::collectUserIds($item->get()), ...$userIds])));
    }

    /**
     * @return list<int>
     */
    public function takeDirtyUsers(): array
    {
        $item = $this->pool->readItem($this->keys->formatKey(self::DIRTY));
        $dirty = self::collectUserIds($item?->get());
        if ($item !== null && $dirty !== []) {
            $this->saveItem($item, []);
        }

        return $dirty;
    }

    public function markContentChanged(): void
    {
        $this->saveToken(self::CONTENT, Uuid::v4()->toRfc4122());
    }

    public function findUnseenContentToken(): ?string
    {
        $token = $this->pool->readItem($this->keys->formatKey(self::CONTENT))?->get();
        if (!\is_string($token)) {
            return null;
        }

        $seen = $this->pool->readItem($this->keys->formatKey(self::CONTENT_SEEN))?->get();

        return $token === $seen ? null : $token;
    }

    public function recordContentSeen(string $token): void
    {
        $this->saveToken(self::CONTENT_SEEN, $token);
    }

    private function saveToken(string $name, string $token): void
    {
        $item = $this->pool->readItem($this->keys->formatKey($name));
        if ($item !== null) {
            $this->saveItem($item, $token);
        }
    }

    /**
     * @param list<int>|string $value
     */
    private function saveItem(CacheItemInterface $item, array|string $value): void
    {
        $this->pool->saveItem($item->set($value)->expiresAfter(ListPageStore::PAGE_TTL_SECONDS));
    }

    /**
     * @return list<int>
     */
    private static function collectUserIds(mixed $value): array
    {
        return \is_array($value) ? array_values(array_filter($value, \is_int(...))) : [];
    }
}
