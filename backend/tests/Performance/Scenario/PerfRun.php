<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

/** What the scenarios of one PHPUnit process collect for PerfTimingsExtension to print when it finishes. */
final class PerfRun
{
    /** @var array<string, float> scenario => wall milliseconds */
    private static array $timings = [];

    public static function recordTiming(string $scenario, float $milliseconds): void
    {
        self::$timings[$scenario] = $milliseconds;
    }

    /** @return array<string, float> */
    public static function timings(): array
    {
        return self::$timings;
    }
}
