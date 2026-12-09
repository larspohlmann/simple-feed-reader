<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Model;

enum ListPageSource: string
{
    case Cache = 'cache';
    case CachePatched = 'cache-patched';
    case DatabaseCached = 'database-cached';
    case DatabaseNotStored = 'database-not-stored';
    case DatabaseUncached = 'database-uncached';
    case DatabaseCacheOff = 'database-cache-off';
}
