<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\EntryListPages;

use App\Repository\EntryQuery;

interface EntryListPagesInterface
{
    public function buildPageJson(EntryQuery $query): string;
}
