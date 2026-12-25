<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/** Reads and writes a map as text, one entry per line. */
final readonly class CoverageMapFiles
{
    private const string REACH = '/reach.tsv';
    private const string TESTS = '/tests.tsv';
    private const string LINES = '/lines.tsv';
    private const string METHOD_SUFFIX = '()';

    public function __construct(private string $directory)
    {
    }

    public function read(): CoverageMap
    {
        $reachingTests = [];
        foreach ($this->readBlocks(self::REACH) as [$source, , $rows]) {
            $reachingTests[$source] = array_column($rows, 0);
        }

        return new CoverageMap($reachingTests, $this->readTestRecords(), $this->readSourceCoverages());
    }

    public function write(CoverageMap $map): void
    {
        $reachLines = [];
        foreach (self::sortByKey(array_filter($map->reachingTests)) as $source => $tests) {
            sort($tests);
            array_push($reachLines, $source, ...array_map(static fn (string $test) => "\t" . $test, $tests));
        }
        $this->writeLines(self::REACH, $reachLines);

        $testLines = [];
        foreach (self::sortByKey($map->testRecords) as $test => $recorded) {
            $testLines[] = sprintf("%s\t%s\t%.1f", $test, $recorded->testHash, $recorded->seconds);
        }
        $this->writeLines(self::TESTS, $testLines);

        $coverageLines = [];
        foreach (self::sortByKey($map->sourceCoverages) as $source => $coverage) {
            $coverageLines[] = $source . "\t" . $coverage->sourceHash;
            foreach (self::sortByKey($coverage->methods) as $method => $range) {
                $coverageLines[] = "\t" . $method . self::METHOD_SUFFIX . "\t" . $range;
            }
            foreach (self::sortByKey($coverage->linesByTest) as $test => $ranges) {
                $coverageLines[] = "\t" . $test . "\t" . $ranges;
            }
        }
        $this->writeLines(self::LINES, $coverageLines);
    }

    /** @return array<string, TestRecord> */
    private function readTestRecords(): array
    {
        $testRecords = [];
        foreach ($this->readBlocks(self::TESTS) as [$test, $fields]) {
            $testRecords[$test] = new TestRecord($fields[0] ?? '', (float) ($fields[1] ?? 0));
        }

        return $testRecords;
    }

    /** @return array<string, SourceCoverage> */
    private function readSourceCoverages(): array
    {
        $sourceCoverages = [];
        foreach ($this->readBlocks(self::LINES) as [$source, $fields, $rows]) {
            $methods = $linesByTest = [];
            foreach ($rows as $row) {
                $name = $row[0];
                if (str_ends_with($name, self::METHOD_SUFFIX)) {
                    $methods[substr($name, 0, -strlen(self::METHOD_SUFFIX))] = $row[1] ?? '';
                } else {
                    $linesByTest[$name] = $row[1] ?? '';
                }
            }
            $sourceCoverages[$source] = new SourceCoverage($fields[0] ?? '', $methods, $linesByTest);
        }

        return $sourceCoverages;
    }

    /**
     * A line without a leading tab opens a block; the lines with one belong to it.
     *
     * @return iterable<array{string, list<string>, list<non-empty-list<string>>}> head, its further fields, the rows
     */
    private function readBlocks(string $file): iterable
    {
        $path = $this->directory . $file;
        $lines = is_file($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        $head = null;
        $fields = $rows = [];
        foreach ($lines === false ? [] : $lines as $line) {
            if ($line[0] === "\t") {
                $rows[] = explode("\t", substr($line, 1));
                continue;
            }
            if ($head !== null) {
                yield [$head, $fields, $rows];
            }
            $fields = explode("\t", $line);
            $head = array_shift($fields);
            $rows = [];
        }
        if ($head !== null) {
            yield [$head, $fields, $rows];
        }
    }

    /** @param list<string> $lines */
    private function writeLines(string $file, array $lines): void
    {
        if (!is_dir($this->directory)) {
            mkdir($this->directory, recursive: true);
        }
        file_put_contents($this->directory . $file, $lines === [] ? '' : implode("\n", $lines) . "\n");
    }

    /**
     * @template Value
     *
     * @param array<string, Value> $values
     *
     * @return array<string, Value>
     */
    private static function sortByKey(array $values): array
    {
        ksort($values, SORT_STRING);

        return $values;
    }
}
