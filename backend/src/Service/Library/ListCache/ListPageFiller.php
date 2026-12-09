<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Repository\EntryQuery;
use App\Service\Foundation\UserChanges\UserChanges;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;
use App\Service\Library\ListCache\Model\ListPageModel;
use App\Service\Library\ListCache\Model\ListPageSource;
use App\Service\Library\ListCache\Model\StoredListPageModel;
use Psr\Clock\ClockInterface;

final readonly class ListPageFiller
{
    public function __construct(
        private EntryListPagesInterface $pages,
        private ListPageStore $store,
        private UserChanges $userChanges,
        private ClockInterface $clock,
    ) {
    }

    public function fillPage(EntryQuery $query, string $pageKey): ListPageModel
    {
        // Read before the build: a change recorded while it runs is newer than the stamp, so a read applies it.
        $stamp = $this->userChanges->findLatestId($query->userId);
        $builtAt = $this->clock->now();
        $json = $this->pages->buildPage($query)->json;
        $page = new StoredListPageModel($json, $stamp, $builtAt, $this->clock->now());
        if (!$this->store->savePage($query->userId, $pageKey, $page)) {
            return new ListPageModel($json, ListPageSource::DatabaseNotStored);
        }

        return new ListPageModel($json, ListPageSource::DatabaseCached, $page->toTimes());
    }
}
