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
    case Labeled = 'labeled';
    case Shared = 'shared';
    case Liked = 'liked';
    case Viewed = 'viewed';
    case ForYou = 'for-you';

    /** The muted list's one rule (#2649): it lists exactly what Settings counts, so all items, read or not. */
    public const string MUTED_LISTING_RULE = 'muted=1 needs view=all and no narrower scope.';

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
        return match ($this) {
            self::All, self::Unread, self::Labeled, self::Viewed => true,
            default => false,
        };
    }

    public function allowsMutedListing(): bool
    {
        return $this === self::All;
    }

    public function allowsLabelScope(): bool
    {
        return $this === self::Favorites || $this === self::Kept || $this === self::Labeled;
    }

    public function allowsUnreadFilter(): bool
    {
        return $this === self::Labeled;
    }

    /**
     * Checked before an EntryQuery exists, so for-you, which never builds one, is refused too.
     *
     * @throws ValidationException when the view is not all
     */
    public function requireMutedListing(): self
    {
        if (!$this->allowsMutedListing()) {
            throw new ValidationException(['muted' => [self::MUTED_LISTING_RULE]]);
        }

        return $this;
    }
}
