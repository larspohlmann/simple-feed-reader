<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Tests\Performance\Plan\BaselineEntry;

/** What the scenarios of one PHPUnit process collect for PerfTimingsExtension to print and write when it finishes. */
final class PerfRun
{
    public const string BASELINE_FILE = __DIR__ . '/../baseline.json';

    /** @var array<string, float> scenario => wall milliseconds */
    private static array $timings = [];

    /** @var array<string, array<string, BaselineEntry>> scenario => statement key => entry */
    private static array $entries = [];

    /** @var list<string> ids of the tests that failed or errored */
    private static array $brokenTests = [];

    public static function isUpdatingBaseline(): bool
    {
        return ($_SERVER['PERF_UPDATE_BASELINE'] ?? getenv('PERF_UPDATE_BASELINE')) === '1';
    }

    public static function recordTiming(string $scenario, float $milliseconds): void
    {
        self::$timings[$scenario] = $milliseconds;
    }

    /** @param array<string, BaselineEntry> $entries */
    public static function recordEntries(string $scenario, array $entries): void
    {
        if (isset(self::$entries[$scenario])) {
            throw new \LogicException('Two perf tests record plans under the scenario name ' . $scenario);
        }
        self::$entries[$scenario] = $entries;
    }

    public static function recordBrokenTest(string $testId): void
    {
        self::$brokenTests[] = $testId;
    }

    /** @return list<string> */
    public static function brokenTests(): array
    {
        return self::$brokenTests;
    }

    /** @return array<string, float> */
    public static function timings(): array
    {
        return self::$timings;
    }

    /** @return array<string, array<string, BaselineEntry>> */
    public static function entries(): array
    {
        return self::$entries;
    }
}
