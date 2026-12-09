<?php

declare(strict_types=1);

namespace App\Enum;

use App\Enum\Support\BackedValues;

enum FeedLanguage: string
{
    use BackedValues;

    case German = 'de';
    case English = 'en';
    case French = 'fr';
    case Spanish = 'es';

    public function englishName(): string
    {
        return match ($this) {
            self::German => 'German',
            self::English => 'English',
            self::French => 'French',
            self::Spanish => 'Spanish',
        };
    }

    public static function fromTag(?string $tag): ?self
    {
        if (null === $tag) {
            return null;
        }

        $primarySubtag = preg_split('/[-_]/', strtolower(trim($tag)), 2);

        return self::tryFrom($primarySubtag[0] ?? '');
    }
}
