<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

final readonly class HeadlineOverlapModel
{
    public function __construct(
        public int $earlierEntryId,
        public int $entryId,
        public float $sharedWeight,
        public float $lighterTotal,
    ) {
    }

    public function computeLighterShare(): float
    {
        return $this->sharedWeight / $this->lighterTotal;
    }

    public function formatLighterShare(): string
    {
        return \sprintf('%.3f', floor($this->computeLighterShare() * 1000) / 1000);
    }
}
