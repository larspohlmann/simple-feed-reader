<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\EntryListPages;

use App\Repository\EntryQuery;
use App\Service\Library\ListCache\CurrentListPages;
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
        private CurrentListPages $currentPages,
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

        return $this->currentPages->findCurrentPage($query->userId, $view, $query->order)
            ?? $this->filler->fillPage($query, $view->formatPageKey($query->order));
    }

    private function buildFromDatabase(EntryQuery $query, ListPageSource $source): ListPageModel
    {
        return new ListPageModel($this->inner->buildPage($query)->json, $source);
    }
}
