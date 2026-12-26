<?php

declare(strict_types=1);

namespace App\Enum;

/** Something about an entry its reader can hide. Bits are stored: never reuse or renumber one, and stay below 2 ** 31. */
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
