<?php

declare(strict_types=1);

namespace App\Entity;

final readonly class EntryMarks
{
    public function __construct(
        public ?\DateTimeImmutable $favoritedAt,
        public ?\DateTimeImmutable $keptAt,
        public ?\DateTimeImmutable $likedAt,
    ) {
    }

    public static function none(): self
    {
        return new self(null, null, null);
    }

    public function isFavorite(): bool
    {
        return null !== $this->favoritedAt;
    }

    public function isKept(): bool
    {
        return null !== $this->keptAt;
    }

    /** The later of the favorite and the kept date. */
    public function findLastSavedAt(): ?\DateTimeImmutable
    {
        if (null === $this->favoritedAt || null === $this->keptAt) {
            return $this->favoritedAt ?? $this->keptAt;
        }

        return max($this->favoritedAt, $this->keptAt);
    }

    #[\NoDiscard]
    public function withFavoritedAt(\DateTimeImmutable $when): self
    {
        return clone($this, ['favoritedAt' => $this->favoritedAt ?? $when]);
    }

    #[\NoDiscard]
    public function withoutFavorite(): self
    {
        return clone($this, ['favoritedAt' => null]);
    }

    #[\NoDiscard]
    public function withKeptAt(\DateTimeImmutable $when): self
    {
        return clone($this, ['keptAt' => $this->keptAt ?? $when]);
    }

    #[\NoDiscard]
    public function withoutKept(): self
    {
        return clone($this, ['keptAt' => null]);
    }

    #[\NoDiscard]
    public function withLikedAt(\DateTimeImmutable $likedAt): self
    {
        return clone($this, ['likedAt' => self::earlier($this->likedAt, $likedAt)]);
    }

    #[\NoDiscard]
    public function withoutLike(): self
    {
        return clone($this, ['likedAt' => null]);
    }

    #[\NoDiscard]
    public function withMergedFrom(self $other): self
    {
        return new self(
            self::earlier($this->favoritedAt, $other->favoritedAt),
            self::earlier($this->keptAt, $other->keptAt),
            self::earlier($this->likedAt, $other->likedAt),
        );
    }

    private static function earlier(?\DateTimeImmutable $left, ?\DateTimeImmutable $right): ?\DateTimeImmutable
    {
        if (null === $left || null === $right) {
            return $left ?? $right;
        }

        return $left <= $right ? $left : $right;
    }
}
