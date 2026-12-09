<?php

declare(strict_types=1);

namespace App\Enum;

enum ListCacheStore: string
{
    case Off = 'off';
    case Filesystem = 'filesystem';
    case Redis = 'redis';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $store): string => $store->value, self::cases());
    }
}
