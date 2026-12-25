<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

final readonly class TestRecord
{
    private const float NEGLIGIBLE_SECONDS = 1.0;

    public function __construct(public string $testHash, public float $seconds)
    {
    }

    /** Keeps the earlier time unless it changed a lot, so that a run does not rewrite every line of the map. */
    #[\NoDiscard]
    public function withSteadySeconds(?self $earlier): self
    {
        if ($earlier === null || !$this->isCloseTo($earlier->seconds)) {
            return $this;
        }

        return clone($this, ['seconds' => $earlier->seconds]);
    }

    private function isCloseTo(float $earlierSeconds): bool
    {
        return abs($this->seconds - $earlierSeconds) < self::NEGLIGIBLE_SECONDS
            || ($this->seconds < 2 * $earlierSeconds && $earlierSeconds < 2 * $this->seconds);
    }
}
