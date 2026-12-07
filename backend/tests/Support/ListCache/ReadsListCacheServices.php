<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageStore;

trait ReadsListCacheServices
{
    private function opens(): ListOpens
    {
        $opens = self::getContainer()->get(ListOpens::class);
        self::assertInstanceOf(ListOpens::class, $opens);

        return $opens;
    }

    private function store(): ListPageStore
    {
        $store = self::getContainer()->get(ListPageStore::class);
        self::assertInstanceOf(ListPageStore::class, $store);

        return $store;
    }
}
