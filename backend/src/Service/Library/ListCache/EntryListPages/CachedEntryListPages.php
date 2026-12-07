<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\EntryListPages;

use App\Repository\EntryQuery;
use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageStore;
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

    public function buildPageJson(EntryQuery $query): string
    {
        $view = ListViewModel::fromQuery($query);
        if ($view === null || !$this->pages->isAvailable()) {
            return $this->inner->buildPageJson($query);
        }

        if ($this->opens->recordOpen($query->userId, $view->toKey())) {
            $this->marks->markUserDirty($query->userId);
        }

        // Read before the build, so a write landing during it makes the save a no-op.
        $generation = $this->pages->readGeneration($query->userId);
        $pageKey = $view->formatPageKey($query->order);
        $cachedPage = $this->pages->findPage($query->userId, $pageKey);
        if ($cachedPage !== null) {
            return $cachedPage;
        }

        $pageJson = $this->inner->buildPageJson($query);
        $this->pages->savePageIfGeneration($query->userId, $pageKey, $pageJson, $generation);

        return $pageJson;
    }
}
