<?php

declare(strict_types=1);

namespace App\Enum;

use App\Exception\ValidationException;

enum EntryView: string
{
    use RequestValueParsing;

    case All = 'all';
    case Unread = 'unread';
    case Favorites = 'favorites';
    case Kept = 'kept';
    case Shared = 'shared';
    case Liked = 'liked';
    case Viewed = 'viewed';
    case ForYou = 'for-you';

    /**
     * @throws ValidationException when the value names no view
     */
    public static function fromRequestValue(?string $value): self
    {
        if ($value === null) {
            return self::All;
        }

        return self::caseOrRefusal($value, 'view');
    }

    public function isChronological(): bool
    {
        return $this === self::All || $this === self::Unread;
    }

    public function hidesMutedEntries(): bool
    {
        return $this === self::All || $this === self::Unread || $this === self::Viewed;
    }

    /**
     * @throws ValidationException when the view lists only entries a mute never hides
     */
    public function requireMutedListing(): self
    {
        if (!$this->hidesMutedEntries()) {
            throw new ValidationException(['muted' => ['muted=1 needs view=all, unread or viewed.']]);
        }

        return $this;
    }
}
