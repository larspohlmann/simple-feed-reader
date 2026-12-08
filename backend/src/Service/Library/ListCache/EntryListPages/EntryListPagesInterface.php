<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\EntryListPages;

use App\Repository\EntryQuery;
use App\Service\Library\ListCache\Model\ListPageModel;

interface EntryListPagesInterface
{
    public function buildPage(EntryQuery $query): ListPageModel;
}
