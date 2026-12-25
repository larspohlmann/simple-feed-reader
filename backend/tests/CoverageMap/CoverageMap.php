<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/** Which test file reaches which src file, and the line coverage of the src files that branches changed. */
final readonly class CoverageMap
{
    /**
     * @param array<string, list<string>>   $reachingTests test files by src file
     * @param array<string, TestRecord>   $testRecords by test file
     * @param array<string, SourceCoverage> $sourceCoverages by src file
     */
    public function __construct(
        public array $reachingTests = [],
        public array $testRecords = [],
        public array $sourceCoverages = [],
    ) {
    }

    /**
     * @param list<string> $sources
     *
     * @return list<string>
     */
    public function findTestsReaching(array $sources): array
    {
        $tests = array_merge([], ...array_map(fn (string $source) => $this->reachingTests[$source] ?? [], $sources));

        return array_values(array_unique($tests));
    }

    #[\NoDiscard]
    public function withoutEntriesOf(self $others): self
    {
        $reachingTests = [];
        foreach ($this->reachingTests as $source => $tests) {
            $reachingTests[$source] = array_values(array_diff($tests, $others->reachingTests[$source] ?? []));
        }

        return new self(
            array_filter($reachingTests),
            array_filter(
                $this->testRecords,
                static fn (TestRecord $record, string $test) => $record != ($others->testRecords[$test] ?? null),
                ARRAY_FILTER_USE_BOTH,
            ),
            $this->sourceCoverages,
        );
    }

    /** Drops the entries of files that no longer exist. */
    #[\NoDiscard]
    public function withFilesIn(string $backendDirectory): self
    {
        $exists = static fn (string $file) => is_file($backendDirectory . '/' . $file);

        return new self(
            array_map(
                static fn (array $tests) => array_values(array_filter($tests, $exists)),
                array_filter($this->reachingTests, $exists, ARRAY_FILTER_USE_KEY),
            ),
            array_filter($this->testRecords, $exists, ARRAY_FILTER_USE_KEY),
            array_filter($this->sourceCoverages, $exists, ARRAY_FILTER_USE_KEY),
        );
    }
}
