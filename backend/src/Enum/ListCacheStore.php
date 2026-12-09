<?php

declare(strict_types=1);

namespace App\Enum;

use App\Enum\Support\BackedValues;

enum ListCacheStore: string
{
    use BackedValues;

    case Off = 'off';
    case Filesystem = 'filesystem';
    case Redis = 'redis';
}
