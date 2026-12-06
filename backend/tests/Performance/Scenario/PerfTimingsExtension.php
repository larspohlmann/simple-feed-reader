<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Tests\Performance\Plan\BaselineFile;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

final readonly class PerfTimingsExtension implements Extension, ExecutionFinishedSubscriber
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscribers($this, new PerfFailureSubscriber(), new PerfErrorSubscriber());
    }

    public function notify(ExecutionFinished $event): void
    {
        fwrite(STDOUT, $this->formatTimings(PerfRun::timings()));
        if (PerfRun::isUpdatingBaseline()) {
            fwrite(STDOUT, $this->writeBaseline());
        }
    }

    /** A broken scenario recorded no plans, and the whole-file rewrite would silently drop its baseline. */
    private function writeBaseline(): string
    {
        $brokenTests = PerfRun::brokenTests();
        if ($brokenTests !== []) {
            return sprintf(
                "Plan baseline NOT written: %d test(s) failed or errored, so their plans are missing:\n  %s\n",
                count($brokenTests),
                implode("\n  ", $brokenTests),
            );
        }
        $entries = PerfRun::entries();
        BaselineFile::write(PerfRun::BASELINE_FILE, $entries);

        return sprintf("Plan baseline written for %d scenario(s).\n", count($entries));
    }

    /** @param array<string, float> $timings */
    private function formatTimings(array $timings): string
    {
        if ($timings === []) {
            return '';
        }
        $width = max(array_map(strlen(...), [...array_keys($timings), 'scenario']));
        $table = "\n\nTimings (informational, not asserted)\n" . str_pad('scenario', $width) . " | ms\n";
        foreach ($timings as $scenario => $milliseconds) {
            $table .= str_pad($scenario, $width) . ' | ' . number_format($milliseconds, 1) . "\n";
        }

        return $table;
    }
}
