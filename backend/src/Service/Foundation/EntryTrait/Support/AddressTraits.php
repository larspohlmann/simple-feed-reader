<?php

declare(strict_types=1);

namespace App\Service\Foundation\EntryTrait\Support;

use App\Entity\EntryTraits;
use App\Enum\EntryTrait;
use App\Service\Foundation\Url\Support\YouTubeUrl;

/** The traits an entry's address alone tells. */
final class AddressTraits
{
    public static function detectTraits(?string $url): EntryTraits
    {
        return YouTubeUrl::isShort($url) ? EntryTraits::fromTraits(EntryTrait::YouTubeShort) : new EntryTraits();
    }

    private function __construct()
    {
    }
}
