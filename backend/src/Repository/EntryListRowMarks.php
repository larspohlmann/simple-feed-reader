<?php

declare(strict_types=1);

namespace App\Repository;

/**
 * The reader's own marks on a row's entry; isHidden already has the subscription's watermark folded in. latestLikeAt
 * is set only on a list ordered by it.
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
        public ?\DateTimeImmutable $latestLikeAt = null,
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
