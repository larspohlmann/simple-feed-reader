<?php

declare(strict_types=1);

namespace App\Service\Library\Reading\Model;

/** A partial state change: a null flag stays as it is. */
final readonly class EntryStateChangeModel
{
    public function __construct(
        public ?bool $isHidden = null,
        public ?bool $isFavorite = null,
        public ?bool $isKept = null,
        public ?bool $isViewed = null,
        public ?bool $isShared = null,
    ) {
    }

    public function hasMarkChange(): bool
    {
        return null !== $this->isFavorite || null !== $this->isKept;
    }

    public function hasReadStateChange(): bool
    {
        return null !== $this->isHidden || null !== $this->isViewed;
    }

    public function isRemovingProtection(): bool
    {
        return false === $this->isFavorite || false === $this->isKept || false === $this->isShared;
    }
}
