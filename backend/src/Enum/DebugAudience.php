<?php

declare(strict_types=1);

namespace App\Enum;

enum DebugAudience: string
{
    case Off = 'off';
    case Admins = 'admins';
    case Everyone = 'everyone';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $audience): string => $audience->value, self::cases());
    }
}
