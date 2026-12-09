<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

final readonly class ListCacheKeys
{
    public function __construct(
        private string $listCachePrefix,
        private string $listCacheRelease,
    ) {
    }

    public function prefix(): string
    {
        return $this->listCachePrefix;
    }

    public function formatPageKey(int $userId, string $pageKey): string
    {
        return $this->formatKey('p.' . $this->listCacheRelease . '.' . $userId . '.' . hash('xxh128', $pageKey));
    }

    public function formatOpensKey(int $userId): string
    {
        return $this->formatKey('u.' . $userId . '.opens');
    }

    public function usersKey(): string
    {
        return $this->formatKey('users');
    }

    public function dirtyKey(): string
    {
        return $this->formatKey('dirty');
    }

    public function contentKey(): string
    {
        return $this->formatKey('content');
    }

    public function contentSeenKey(): string
    {
        return $this->formatKey('content-seen');
    }

    public function poolPrunedKey(): string
    {
        return $this->formatKey('pool-pruned');
    }

    private function formatKey(string $name): string
    {
        return $this->listCachePrefix . $name;
    }
}
