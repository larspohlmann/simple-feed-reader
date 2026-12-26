<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\EntryTrait;
use Doctrine\ORM\Mapping as ORM;

/** A set of traits in one number: those an entry has, or those a reader hides. */
#[ORM\Embeddable]
final readonly class EntryTraits
{
    public function __construct(
        #[ORM\Column(name: 'traits', options: ['default' => 0])]
        private int $bits = 0,
    ) {
    }

    public static function fromTraits(EntryTrait ...$traits): self
    {
        return new self(array_reduce(
            $traits,
            static fn (int $bits, EntryTrait $trait): int => $bits | $trait->bit(),
            0,
        ));
    }

    /** A name no case of this version knows is dropped. */
    public static function fromNames(string ...$names): self
    {
        return self::fromTraits(...array_filter(array_map(EntryTrait::tryFrom(...), $names)));
    }

    public function has(EntryTrait $trait): bool
    {
        return ($this->bits & $trait->bit()) !== 0;
    }

    /** Keeps the bits no case of this version knows. */
    #[\NoDiscard]
    public function changedBy(EntryTraitsChange $change): self
    {
        return new self(($this->bits | $change->added->bits) & ~$change->removed->bits);
    }

    /** @return list<string> */
    public function toNames(): array
    {
        return array_column(array_filter(EntryTrait::cases(), $this->has(...)), 'value');
    }

    public function toBits(): int
    {
        return $this->bits;
    }
}
