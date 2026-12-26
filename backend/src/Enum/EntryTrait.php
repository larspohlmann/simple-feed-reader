<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Something about an entry its reader can hide. Bits are stored: never reuse or renumber one, and stay below 2 ** 31.
 * A restore works traits out from the address again, so a trait the address does not tell must also be in the backup.
 */
enum EntryTrait: string
{
    case YouTubeShort = 'youtube_short';

    public function bit(): int
    {
        return match ($this) {
            self::YouTubeShort => 1,
        };
    }
}
