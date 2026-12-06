<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

use App\Tests\Performance\Plan\BaselineFile;
use App\Tests\Performance\Plan\BaselineMerge;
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
            fwrite(STDOUT, $this->recordRun());
        }
    }

    private function recordRun(): string
    {
        $brokenTests = PerfRun::brokenTests();
        if ($brokenTests !== []) {
            return sprintf(
                "Plan run %s NOT recorded: %d test(s) failed or errored, so their plans are missing:\n  %s\n",
                PerfRun::updateRun(),
                count($brokenTests),
                implode("\n  ", $brokenTests),
            );
        }
        $entries = PerfRun::entries();
        if (!PerfRun::isFirstUpdateRun()) {
            $entries = BaselineMerge::mergeRuns(BaselineFile::read(PerfRun::UPDATE_RUNS_FILE), $entries);
        }
        BaselineFile::write(PerfRun::UPDATE_RUNS_FILE, $entries);

        return sprintf("Plan run %s recorded for %d scenario(s).\n", PerfRun::updateRun(), count($entries));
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
