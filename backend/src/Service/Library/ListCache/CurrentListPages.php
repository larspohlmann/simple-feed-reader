<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Enum\ListOrder;
use App\Enum\UserChangeKind;
use App\Service\Foundation\UserChanges\Model\UserChangeLogModel;
use App\Service\Foundation\UserChanges\UserChanges;
use App\Service\Library\ListCache\Model\ListPageModel;
use App\Service\Library\ListCache\Model\ListPageSource;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Library\ListCache\Support\ListPagePatch;

final readonly class CurrentListPages
{
    public function __construct(
        private ListPageStore $pages,
        private UserChanges $userChanges,
    ) {
    }

    public function findCurrentPage(int $userId, ListViewModel $view, ListOrder $order): ?ListPageModel
    {
        $page = $this->pages->findPage($userId, $view->formatPageKey($order));
        if ($page === null) {
            return null;
        }
        $log = $this->userChanges->findSince($userId, $page->stamp);
        if ($log->isEmpty()) {
            return new ListPageModel($page->json, ListPageSource::Cache, $page->toTimes());
        }
        if (!$log->hasOnly(UserChangeKind::EntryState) || $this->isTooLongToPatch($log)) {
            return null;
        }

        $patched = ListPagePatch::withReadStates($page->json, $log->collectEntryStates(), $view->isUnreadView());

        return $patched === null ? null : new ListPageModel($patched, ListPageSource::CachePatched, $page->toTimes());
    }

    private function isTooLongToPatch(UserChangeLogModel $log): bool
    {
        return \count($log->changes) > ReaderWrites::MAX_PATCHED_STATES;
    }
}
