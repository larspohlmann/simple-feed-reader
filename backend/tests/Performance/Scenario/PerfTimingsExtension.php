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
        $facade->registerSubscriber($this);
    }

    public function notify(ExecutionFinished $event): void
    {
        fwrite(STDOUT, $this->formatTimings(PerfRun::timings()));
        if (!PerfRun::isUpdatingBaseline()) {
            return;
        }
        $entries = PerfRun::entries();
        BaselineFile::write(PerfRun::BASELINE_FILE, $entries);
        fwrite(STDOUT, sprintf("Plan baseline written for %d scenario(s).\n", count($entries)));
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
