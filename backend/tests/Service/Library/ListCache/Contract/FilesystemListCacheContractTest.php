<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache\Contract;

use App\Enum\ListCacheStore;

final class FilesystemListCacheContractTest extends ListCacheContractTestCase
{
    protected static function store(): ListCacheStore
    {
        return ListCacheStore::Filesystem;
    }
}
