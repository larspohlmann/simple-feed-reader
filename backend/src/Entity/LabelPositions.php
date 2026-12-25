<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\LabelCollection;

final readonly class LabelPositions
{
    public function __construct(
        public int $labeled = 0,
        public int $favorites = 0,
        public int $kept = 0,
    ) {
    }

    public static function fromSharedPosition(int $position): self
    {
        return new self($position, $position, $position);
    }

    public function getPositionIn(LabelCollection $collection): int
    {
        return match ($collection) {
            LabelCollection::Labeled => $this->labeled,
            LabelCollection::Favorites => $this->favorites,
            LabelCollection::Kept => $this->kept,
        };
    }

    #[\NoDiscard]
    public function withPositionIn(LabelCollection $collection, int $position): self
    {
        return match ($collection) {
            LabelCollection::Labeled => clone($this, ['labeled' => $position]),
            LabelCollection::Favorites => clone($this, ['favorites' => $position]),
            LabelCollection::Kept => clone($this, ['kept' => $position]),
        };
    }
}
