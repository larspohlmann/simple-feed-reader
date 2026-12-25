<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/** Combines the base with the branches' maps. Where two know the same file, the one that fits its current state wins. */
final readonly class CoverageMapOverlay
{
    public function __construct(private string $backendDirectory)
    {
    }

    public function combine(CoverageMap ...$maps): CoverageMap
    {
        $reachingTests = $testRecords = $sourceCoverages = [];
        foreach ($maps as $map) {
            foreach ($map->reachingTests as $source => $tests) {
                $reachingTests[$source] = [...$reachingTests[$source] ?? [], ...$tests];
            }
            foreach ($map->testRecords as $test => $record) {
                if (!isset($testRecords[$test]) || $this->isCurrent($test, $record->testHash)) {
                    $testRecords[$test] = $record;
                }
            }
            foreach ($map->sourceCoverages as $source => $coverage) {
                if (!isset($sourceCoverages[$source]) || $this->isCurrent($source, $coverage->sourceHash)) {
                    $sourceCoverages[$source] = $coverage;
                }
            }
        }

        return new CoverageMap(
            array_map(static fn (array $tests) => array_values(array_unique($tests)), $reachingTests),
            $testRecords,
            $sourceCoverages,
        );
    }

    private function isCurrent(string $file, string $hash): bool
    {
        $path = $this->backendDirectory . '/' . $file;

        return is_file($path) && sha1_file($path) === $hash;
    }
}
