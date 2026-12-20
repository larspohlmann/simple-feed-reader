<?php

declare(strict_types=1);

namespace App\Repository;

use App\Enum\EntryView;

/**
 * Which instant a keyset list orders by: effectiveDate, except "viewed", "shared", "favorites" and "kept",
 * ordered by when they happened. The ORDER BY column, the keyset predicate and the next cursor's instant all come
 * from here, or cursor and list drift.
 */
enum EntryListSort
{
    case PublishedDate;
    case ViewedAt;
    case SharedAt;
    case FavoritedAt;
    case KeptAt;

    /**
     * The sort every date-ordered list shares, and the fallback for a view
     * that names no history instant.
     */
    public static function forView(EntryView $view): self
    {
        return match ($view) {
            EntryView::Viewed => self::ViewedAt,
            EntryView::Shared => self::SharedAt,
            EntryView::Favorites => self::FavoritedAt,
            EntryView::Kept => self::KeptAt,
            default => self::PublishedDate,
        };
    }

    /**
     * The DQL expression this sort orders and keyset-filters on. Both aliases
     * (`e` for the entry, `es` for the caller's state row) are present in the
     * shared list-row query builder, so either is safe to name here.
     */
    public function orderColumn(): string
    {
        return match ($this) {
            self::PublishedDate => 'e.dates.effectiveDate',
            self::ViewedAt => 'es.viewedAt',
            self::SharedAt => 'esh.sharedAt',
            self::FavoritedAt => 'es.favoritedAt',
            self::KeptAt => 'es.keptAt',
        };
    }

    /**
     * The row's instant for this sort, which becomes the next cursor. A null viewedAt, sharedAt, favoritedAt or keptAt
     * means the projection and the view's filter disagree: a fault, never a case to paper over.
     */
    public function requireInstant(EntryListRow $row): \DateTimeImmutable
    {
        return match ($this) {
            self::PublishedDate => $row->entry->getEffectiveDate(),
            self::ViewedAt => $row->marks->viewedAt ?? throw new \LogicException(
                'A viewed entry list row must carry a viewedAt instant.',
            ),
            self::SharedAt => $row->marks->sharedAt ?? throw new \LogicException(
                'A shared entry list row must carry a sharedAt instant.',
            ),
            self::FavoritedAt => $row->marks->favoritedAt ?? throw new \LogicException(
                'A favorited entry list row must carry a favoritedAt instant.',
            ),
            self::KeptAt => $row->marks->keptAt ?? throw new \LogicException(
                'A kept entry list row must carry a keptAt instant.',
            ),
        };
    }
}
