<?php

declare(strict_types=1);

namespace App\Http;

use App\Repository\EntryListRepository;
use App\Repository\EntryListSort;
use App\Repository\EntryQuery;
use App\Service\Library\EntryList\EntryListRowEnricher;
use App\Service\Library\ListCache\EntryListPages\EntryListPagesInterface;
use App\Service\Library\ListCache\Model\ListPageModel;
use App\Service\Library\ListCache\Model\ListPageSource;
use Symfony\Component\HttpFoundation\JsonResponse;

/** A page of the entry list as the JSON body `GET /api/entries` answers, built from the database. */
final readonly class EntryListPageJson implements EntryListPagesInterface
{
    public function __construct(
        private EntryListRepository $entryList,
        private EntryListRowEnricher $enricher,
        private EntryPage $entryPage,
    ) {
    }

    public function buildPage(EntryQuery $query): ListPageModel
    {
        $rows = $this->enricher->enrichContent($this->entryList->listForUser($query), $query->userId);
        $page = $this->entryPage->from($rows, $query->limit, EntryListSort::forView($query->view));

        return new ListPageModel(
            json_encode($page, JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_THROW_ON_ERROR),
            ListPageSource::DatabaseCacheOff,
        );
    }
}
