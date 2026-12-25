<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/** Replaces the entries of the tests that ran and keeps the rest. */
final readonly class CoverageMapUpdate
{
    public function __construct(private BranchChanges $changes, private string $backendDirectory)
    {
    }

    public function apply(CoverageMap $map, CoverageReport $report): CoverageMap
    {
        $ranTests = $report->readTestRecords();
        $map = $map->withFilesIn($this->backendDirectory);
        $reachingTests = $map->reachingTests;
        $sourceCoverages = array_intersect_key($map->sourceCoverages, array_flip($this->changes->sources));

        foreach ($report->readSourceCoverages() as $source => $coverage) {
            if (in_array($source, $this->changes->sources, true)) {
                $merged = $this->mergeCoverage($sourceCoverages[$source] ?? null, $coverage, $ranTests);
                $sourceCoverages[$source] = $merged;
                $reachingTests[$source] = array_keys($merged->linesByTest);
                continue;
            }
            $tests = array_keys($coverage->linesByTest);
            // Nothing is dropped for an unchanged file: about one entry in a thousand comes and goes with test order.
            $reachingTests[$source] = array_values(array_unique([...$reachingTests[$source] ?? [], ...$tests]));
        }

        return new CoverageMap(
            $reachingTests,
            $this->mergeTestRecords($map->testRecords, $ranTests),
            $sourceCoverages,
        );
    }

    /**
     * The lines of the tests that did not run hold as long as the src file is the same.
     *
     * @param array<string, TestRecord> $ranTests
     */
    private function mergeCoverage(?SourceCoverage $earlier, SourceCoverage $current, array $ranTests): SourceCoverage
    {
        if ($earlier?->sourceHash !== $current->sourceHash) {
            return $current;
        }
        $others = array_diff_key($earlier->linesByTest, $ranTests);
        $kept = array_filter($others, $this->exists(...), ARRAY_FILTER_USE_KEY);

        return new SourceCoverage(
            $current->sourceHash,
            [...$earlier->methods, ...$current->methods],
            [...$kept, ...$current->linesByTest],
        );
    }

    /**
     * @param array<string, TestRecord> $earlierTests
     * @param array<string, TestRecord> $ranTests
     *
     * @return array<string, TestRecord>
     */
    private function mergeTestRecords(array $earlierTests, array $ranTests): array
    {
        $testRecords = $earlierTests;
        foreach ($ranTests as $test => $ranTest) {
            $testRecords[$test] = $ranTest->withSteadySeconds($testRecords[$test] ?? null);
        }

        return $testRecords;
    }

    private function exists(string $file): bool
    {
        return is_file($this->backendDirectory . '/' . $file);
    }
}
