<?php

declare(strict_types=1);

namespace App\Command;

final class ConsoleOption
{
    public static function parseText(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
