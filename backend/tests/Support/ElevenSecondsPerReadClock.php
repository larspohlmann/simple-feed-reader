<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

/** Reads the inner clock, then moves it on 11 seconds, so each reading finds a later time. */
final readonly class ElevenSecondsPerReadClock implements ClockInterface
{
    public function __construct(private MockClock $inner)
    {
    }

    public function now(): \DateTimeImmutable
    {
        $now = $this->inner->now();
        $this->inner->sleep(11);

        return $now;
    }
}
