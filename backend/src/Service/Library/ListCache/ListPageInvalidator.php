<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Library\ListCache\Model\ReadStateModel;
use App\Service\Library\ListCache\Support\ListPagePatch;

final readonly class ListPageInvalidator
{
    public function __construct(
        private ListPageStore $pages,
        private ListOpens $opens,
        private ListCacheMarks $marks,
        private ListPageRebuilder $rebuilder,
    ) {
    }

    public function rebuildUser(int $userId): void
    {
        if (!$this->pages->isAvailable()) {
            return;
        }
        $this->rebuilder->rebuildUser($userId);
    }

    public function deferRebuild(int $userId): void
    {
        $this->marks->markUserDirty($userId);
    }

    /**
     * @param array<int, ReadStateModel> $states by entry id
     */
    public function patchReadStates(int $userId, array $states): void
    {
        if (!$this->pages->isAvailable()) {
            return;
        }

        $this->pages->patchPages(
            $userId,
            static fn (string $pageKey, string $pageJson): ?string => self::patchPage($pageKey, $pageJson, $states),
        );
        $this->marks->markUserDirty($userId);
    }

    public function evictUser(int $userId): void
    {
        if (!$this->pages->isAvailable()) {
            return;
        }

        $this->pages->evictUser($userId);
        $this->marks->markUserDirty($userId);
    }

    public function forgetUser(int $userId): void
    {
        $this->pages->evictUser($userId);
        $this->opens->forgetUser($userId);
    }

    /**
     * @param array<int, ReadStateModel> $states
     */
    private static function patchPage(string $pageKey, string $pageJson, array $states): ?string
    {
        try {
            return ListPagePatch::withReadStates(
                $pageJson,
                $states,
                ListViewModel::fromPageKey($pageKey)->isUnreadView(),
            );
        } catch (\JsonException | \InvalidArgumentException) {
            return null;
        }
    }
}
