<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Enum\ListCacheStore;
use App\Enum\ListOrder;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Library\ListCache\Model\StoredListPageModel;

final readonly class ListPageStore
{
    public const int PAGE_TTL_SECONDS = 1296000;

    public function __construct(
        private ListCachePool $pool,
        private ListCacheKeys $keys,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->pool->isAvailable();
    }

    public function findPage(int $userId, string $pageKey): ?StoredListPageModel
    {
        $page = $this->pool->readItem($this->keys->formatPageKey($userId, $pageKey))?->get();

        return $page instanceof StoredListPageModel ? $page : null;
    }

    public function savePage(int $userId, string $pageKey, StoredListPageModel $page): bool
    {
        $item = $this->pool->readItem($this->keys->formatPageKey($userId, $pageKey));
        if ($item === null) {
            return false;
        }

        return $this->pool->saveItem($item->set($page)->expiresAfter(self::PAGE_TTL_SECONDS));
    }

    /**
     * @param list<string> $viewKeys
     */
    public function deleteViewPages(int $userId, array $viewKeys): void
    {
        $keys = [];
        foreach ($viewKeys as $viewKey) {
            foreach (ListOrder::cases() as $order) {
                $keys[] = $this->keys->formatPageKey($userId, ListViewModel::formatViewPageKey($viewKey, $order));
            }
        }
        if ($keys === []) {
            return;
        }

        $this->pool->deleteItems($keys);
    }

    public function clearPages(): void
    {
        foreach (ListCacheStore::cases() as $store) {
            $this->pool->clearStore($store);
        }
    }
}
