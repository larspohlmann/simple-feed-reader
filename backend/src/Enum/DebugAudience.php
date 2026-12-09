<?php

declare(strict_types=1);

namespace App\Enum;

use App\Enum\Support\BackedValues;

enum DebugAudience: string
{
    use BackedValues;

    case Off = 'off';
    case Admins = 'admins';
    case Everyone = 'everyone';
}
