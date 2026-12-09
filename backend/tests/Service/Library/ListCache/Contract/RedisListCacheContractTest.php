<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache\Contract;

use App\Enum\ListCacheStore;
use App\Tests\Support\ListCache\RequiresListCacheRedis;

final class RedisListCacheContractTest extends ListCacheContractTestCase
{
    use RequiresListCacheRedis;

    protected function setUp(): void
    {
        self::requireRedisUrl();
        parent::setUp();
    }

    protected static function store(): ListCacheStore
    {
        return ListCacheStore::Redis;
    }
}
