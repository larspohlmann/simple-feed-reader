<?php

declare(strict_types=1);

namespace App\Repository;

/**
 * The reader's own marks on a row's entry; isHidden already has the subscription's watermark folded in.
 * computedSortInstant is set only on a list with a computed sort: its like or label date.
 */
final readonly class EntryListRowMarks
{
    public function __construct(
        public bool $isHidden,
        public ?\DateTimeImmutable $favoritedAt,
        public ?\DateTimeImmutable $keptAt,
        public bool $isLiked,
        public ?\DateTimeImmutable $viewedAt,
        public ?\DateTimeImmutable $sharedAt,
        public ?\DateTimeImmutable $computedSortInstant,
    ) {
    }

    public function isFavorite(): bool
    {
        return null !== $this->favoritedAt;
    }

    public function isKept(): bool
    {
        return null !== $this->keptAt;
    }

    public function isViewed(): bool
    {
        return null !== $this->viewedAt;
    }

    public function isShared(): bool
    {
        return null !== $this->sharedAt;
    }
}
