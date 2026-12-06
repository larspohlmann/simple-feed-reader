<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Tests\Performance\Plan\BaselineEntry;

/** What the scenarios of one PHPUnit process collect for PerfTimingsExtension to print and write when it finishes. */
final class PerfRun
{
    public const string BASELINE_FILE = __DIR__ . '/../baseline.json';

    /** bin/perf.sh --update merges each run's plans here and moves the file onto BASELINE_FILE once every run passed. */
    public const string UPDATE_RUNS_FILE = __DIR__ . '/../../../var/perf-baseline-runs.json';

    /** @var array<string, float> scenario => wall milliseconds */
    private static array $timings = [];

    /** @var array<string, array<string, BaselineEntry>> scenario => statement key => entry */
    private static array $entries = [];

    /** @var list<string> ids of the tests that failed or errored */
    private static array $brokenTests = [];

    public static function isUpdatingBaseline(): bool
    {
        return self::updateRun() !== '';
    }

    public static function isFirstUpdateRun(): bool
    {
        return self::updateRun() === '1';
    }

    public static function updateRun(): string
    {
        $run = $_SERVER['PERF_UPDATE_RUN'] ?? getenv('PERF_UPDATE_RUN');

        return is_string($run) ? $run : '';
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
