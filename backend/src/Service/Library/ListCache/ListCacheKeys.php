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

    public function formatPageKey(int $userId, string $pageKey): string
    {
        return $this->formatKey('p.' . $this->listCacheRelease . '.' . $userId . '.' . hash('xxh128', $pageKey));
    }

    public function formatOpensKey(int $userId): string
    {
        return $this->formatKey('u.' . $userId . '.opens');
    }

    public function formatKey(string $name): string
    {
        return $this->listCachePrefix . $name;
    }

    public function prefix(): string
    {
        return $this->listCachePrefix;
    }
}
