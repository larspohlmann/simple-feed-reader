<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\EntryListPages;

use App\Repository\EntryQuery;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListOpens;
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
        $cachedPage = $this->pages->findPage($query->userId, $pageKey);
        if ($cachedPage !== null) {
            return new ListPageModel($cachedPage, ListPageSource::Cache, $pageKey);
        }

        return $this->fillPage($query, $pageKey);
    }

    private function fillPage(EntryQuery $query, string $pageKey): ListPageModel
    {
        // Read before the build, so a write landing during it makes the save a no-op.
        $generation = $this->pages->readGeneration($query->userId);
        $pageJson = $this->inner->buildPage($query)->json;
        $isSaved = $this->pages->savePageIfGeneration($query->userId, $pageKey, $pageJson, $generation);

        return new ListPageModel($pageJson, $this->resolveFillSource($isSaved));
    }

    private function resolveFillSource(bool $isSaved): ListPageSource
    {
        if ($isSaved) {
            return ListPageSource::DatabaseCached;
        }

        return $this->pages->isAvailable() ? ListPageSource::DatabaseNotStored : ListPageSource::DatabaseCacheOff;
    }

    private function buildFromDatabase(EntryQuery $query, ListPageSource $source): ListPageModel
    {
        return new ListPageModel($this->inner->buildPage($query)->json, $source);
    }
}
