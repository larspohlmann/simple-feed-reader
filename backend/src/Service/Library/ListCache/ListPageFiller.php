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
        return $this->fillPageWithStamp($query, $pageKey, $this->userChanges->findLatestId($query->userId));
    }

    /** @param int $stamp read before the build, so the changes after it reach the page on read */
    public function fillPageWithStamp(EntryQuery $query, string $pageKey, int $stamp): ListPageModel
    {
        $builtAt = $this->clock->now();
        $json = $this->pages->buildPage($query)->json;
        $page = new StoredListPageModel($json, $stamp, $builtAt, $this->clock->now());
        if (!$this->store->savePage($query->userId, $pageKey, $page)) {
            return new ListPageModel($json, ListPageSource::DatabaseNotStored);
        }

        return new ListPageModel($json, ListPageSource::DatabaseCached, $page->toTimes());
    }
}
