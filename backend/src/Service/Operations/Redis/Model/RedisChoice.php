<?php

declare(strict_types=1);

namespace App\Service\Operations\Redis\Model;

enum RedisChoice: string
{
    case Undecided = 'undecided';
    case Enabled = 'enabled';
    case Declined = 'declined';

    public static function fromEnvironment(string $enabled): self
    {
        return match (trim($enabled)) {
            '1' => self::Enabled,
            '0' => self::Declined,
            default => self::Undecided,
        };
    }
}
