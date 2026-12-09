<?php

declare(strict_types=1);

namespace App\Event;

use App\Enum\ListCacheStore;

final readonly class ListCacheSwitched
{
    public function __construct(public ListCacheStore $previous)
    {
    }
}
