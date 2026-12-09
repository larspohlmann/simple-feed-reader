<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\EntryListPages;

use App\Enum\UserChangeKind;
use App\Repository\EntryQuery;
use App\Service\Foundation\UserChanges\UserChanges;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageFiller;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Library\ListCache\Model\ListPageModel;
use App\Service\Library\ListCache\Model\ListPageSource;
use App\Service\Library\ListCache\Model\ListViewModel;
use App\Service\Library\ListCache\Model\StoredListPageModel;
use App\Service\Library\ListCache\Support\ListPagePatch;

final readonly class CachedEntryListPages implements EntryListPagesInterface
{
    public function __construct(
        private EntryListPagesInterface $inner,
        private ListPageStore $pages,
        private ListOpens $opens,
        private ListCacheMarks $marks,
        private UserChanges $userChanges,
        private ListPageFiller $filler,
    ) {
    }

    public function buildPage(EntryQuery $query): ListPageModel
    {
        $view = ListViewModel::fromQuery($query);
        if ($view === null) {
            return $this->buildFromDatabase($query, ListPageSource::DatabaseUncached);
        }
        if (!$this->pages->isAvailable()) {
            return $this->buildFromDatabase($query, ListPageSource::DatabaseCacheOff);
        }

        if ($this->opens->recordOpen($query->userId, $view->toKey())) {
            $this->marks->markUserDirty($query->userId);
        }

        $pageKey = $view->formatPageKey($query->order);
        $page = $this->pages->findPage($query->userId, $pageKey);
        $current = $page === null ? null : $this->findCurrentPage($query->userId, $page, $view);

        return $current ?? $this->filler->fillPage($query, $pageKey);
    }

    private function findCurrentPage(int $userId, StoredListPageModel $page, ListViewModel $view): ?ListPageModel
    {
        $log = $this->userChanges->findSince($userId, $page->stamp);
        if ($log->isEmpty()) {
            return new ListPageModel($page->json, ListPageSource::Cache, $page->toTimes());
        }
        if (!$log->hasOnly(UserChangeKind::EntryState)) {
            return null;
        }

        $patched = ListPagePatch::withReadStates($page->json, $log->collectEntryStates(), $view->isUnreadView());

        return $patched === null ? null : new ListPageModel($patched, ListPageSource::CachePatched, $page->toTimes());
    }

    private function buildFromDatabase(EntryQuery $query, ListPageSource $source): ListPageModel
    {
        return new ListPageModel($this->inner->buildPage($query)->json, $source);
    }
}
