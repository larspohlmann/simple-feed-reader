<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh\Model;

final readonly class HousekeepingWorkModel
{
    public function __construct(
        public int $reclaimed,
        public int $recorded,
        public int $pruned,
    ) {
    }

    #[\NoDiscard]
    public function withReclaimed(int $reclaimed): self
    {
        return clone($this, ['reclaimed' => $reclaimed]);
    }

    public function total(): int
    {
        return $this->reclaimed + $this->recorded + $this->pruned;
    }
}
