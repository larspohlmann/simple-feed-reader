<?php

declare(strict_types=1);

namespace App\Entity;

/** Which traits to add to a set or remove from it; any other stays as it is. */
final readonly class EntryTraitsChange
{
    public function __construct(
        public EntryTraits $added = new EntryTraits(),
        public EntryTraits $removed = new EntryTraits(),
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->added->toBits() === 0 && $this->removed->toBits() === 0;
    }
}
