<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\EntryListPages;

use App\Repository\EntryQuery;
use App\Service\Foundation\UserChanges\UserChanges;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageFiller;
use App\Service\Library\ListCache\ListPageStore;
use App\Service\Library\ListCache\Model\ListPageModel;
use App\Service\Library\ListCache\Model\ListPageSource;
use App\Service\Library\ListCache\Model\ListViewModel;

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
        if ($page !== null && $this->userChanges->findSince($query->userId, $page->stamp)->isEmpty()) {
            return new ListPageModel($page->json, ListPageSource::Cache, $page->toTimes());
        }

        return $this->filler->fillPage($query, $pageKey);
    }

    private function buildFromDatabase(EntryQuery $query, ListPageSource $source): ListPageModel
    {
        return new ListPageModel($this->inner->buildPage($query)->json, $source);
    }
}
