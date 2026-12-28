<?php

declare(strict_types=1);

namespace App\Repository;

use App\Enum\EntryView;

/**
 * Which instant a keyset list orders by: effectiveDate, except a network's posts, ordered by when they were published,
 * and histories and marks, ordered by when they happened.
 * The ORDER BY column, the keyset predicate and the next cursor's instant all come from here, or cursor and list
 * drift.
 */
enum EntryListSort
{
    case PublishedDate;
    case PostedAt;
    case ViewedAt;
    case SharedAt;
    case FavoritedAt;
    case KeptAt;
    case LikedAt;
    case LabeledAt;
    case ScopedLabelAt;

    public const string SORT_INSTANT = 'sortInstant';

    /** A missing or future publish time counts as the fetch, as EntryEffectiveDate has it: nothing outranks it. */
    private const string POSTED_AT = 'CASE WHEN e.dates.publishedAt <= e.dates.createdAt'
        . ' THEN e.dates.publishedAt ELSE e.dates.createdAt END';

    /**
     * The sort every date-ordered list shares, and the fallback for a view
     * that names no history instant. Only the labeled view sorts by its label scope.
     */
    public static function forView(EntryView $view, ?LabelScope $labelScope): self
    {
        return match ($view) {
            EntryView::Viewed => self::ViewedAt,
            EntryView::Shared => self::SharedAt,
            EntryView::Favorites => self::FavoritedAt,
            EntryView::Kept => self::KeptAt,
            EntryView::Liked => self::LikedAt,
            EntryView::Labeled => $labelScope?->labelId === null ? self::LabeledAt : self::ScopedLabelAt,
            default => self::PublishedDate,
        };
    }

    /**
     * The DQL expression this sort orders and keyset-filters on. Both aliases
     * (`e` for the entry, `es` for the caller's state row) are present in the
     * shared list-row query builder, so either is safe to name here. A computed sort's expression may hold subqueries:
     * each copy in one query needs its own $aliasPrefix, as DQL refuses a repeated alias.
     */
    public function orderColumn(string $aliasPrefix = ''): string
    {
        return match ($this) {
            self::PublishedDate => 'e.dates.effectiveDate',
            self::PostedAt => self::POSTED_AT,
            self::ViewedAt => 'es.viewedAt',
            self::SharedAt => 'esh.sharedAt',
            self::FavoritedAt => 'es.favoritedAt',
            self::KeptAt => 'es.keptAt',
            self::LikedAt => EntryLikeDql::buildLatestLikeInstant(EntryAliases::primary(), $aliasPrefix),
            self::LabeledAt => EntryLabelDql::buildLatestInstant(EntryAliases::primary(), $aliasPrefix),
            self::ScopedLabelAt => EntryLabelDql::buildScopedInstant(EntryAliases::primary(), $aliasPrefix),
        };
    }

    /** No column holds the instant: the list query computes it, and selects it as SORT_INSTANT to order and page by. */
    public function isComputed(): bool
    {
        return match ($this) {
            self::PostedAt, self::LikedAt, self::LabeledAt, self::ScopedLabelAt => true,
            default => false,
        };
    }

    /** What ORDER BY names: the order column, or the selected SORT_INSTANT of a computed sort. */
    public function orderTerm(): string
    {
        return $this->isComputed() ? self::SORT_INSTANT : $this->orderColumn();
    }

    /**
     * The row's instant for this sort, which becomes the next cursor. A null instant means the projection and the
     * view's filter disagree: a fault, never a case to paper over.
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
            self::PostedAt, self::LikedAt, self::LabeledAt, self::ScopedLabelAt => $row->marks->computedSortInstant
                ?? throw new \LogicException('A row of a computed sort must carry its computedSortInstant.'),
        };
    }
}
