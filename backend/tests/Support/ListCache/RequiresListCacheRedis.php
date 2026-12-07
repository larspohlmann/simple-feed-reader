<?php

declare(strict_types=1);

namespace App\Tests\Support\ListCache;

trait RequiresListCacheRedis
{
    protected static function requireRedisUrl(): string
    {
        $url = (string) getenv('REDIS_URL');
        if ('' === $url) {
            self::markTestSkipped('REDIS_URL is empty on this leg; the list cache runs against Docker.');
        }

        return $url;
    }
}
