<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

final readonly class MutedTermSliceResultModel
{
    public function __construct(
        public int $slices,
        public int $candidatesScanned,
        public int $entriesMuted,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0);
    }

    #[\NoDiscard]
    public function plus(self $other): self
    {
        return new self(
            $this->slices + $other->slices,
            $this->candidatesScanned + $other->candidatesScanned,
            $this->entriesMuted + $other->entriesMuted,
        );
    }
}
