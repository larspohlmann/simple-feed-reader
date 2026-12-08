<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

use App\Service\Library\ListCache\ListCacheMarks;
use App\Service\Library\ListCache\ListOpens;
use App\Service\Library\ListCache\ListPageStore;

trait ReadsListCacheServices
{
    private function marks(): ListCacheMarks
    {
        $marks = self::getContainer()->get(ListCacheMarks::class);
        self::assertInstanceOf(ListCacheMarks::class, $marks);

        return $marks;
    }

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
