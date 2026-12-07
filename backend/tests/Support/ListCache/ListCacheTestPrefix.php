<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

/** The `list_cache_prefix` services.yaml sets in the test env, for this worker's TEST_TOKEN. */
final readonly class ListCacheTestPrefix
{
    public static function build(): string
    {
        return 'list-cache-test' . (getenv('TEST_TOKEN') ?: '') . ':';
    }
}
