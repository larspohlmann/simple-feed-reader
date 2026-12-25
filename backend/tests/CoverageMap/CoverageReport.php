<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/** The coverage XML and JUnit report of a PHPUnit run. */
final readonly class CoverageReport
{
    private const string EVENTS = '~<method name="(?<method>[^"]+)"[^>]* start="(?<start>\d+)" end="(?<end>\d+)"'
        . '[^>]* coverage="(?<coverage>[\d.]+)"|<line nr="(?<line>\d+)"|<covered by="(?<class>[^":]+)::~';

    public function __construct(private string $directory, private string $backendDirectory)
    {
    }

    /** @return iterable<string, SourceCoverage> by src file */
    public function readSourceCoverages(): iterable
    {
        $xmlDirectory = $this->directory . '/coverage-xml/';
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($xmlDirectory, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), '.php.xml')) {
                $source = 'src/' . substr($file->getPathname(), strlen($xmlDirectory), -strlen('.xml'));
                yield $source => $this->readSourceCoverage($source, (string) file_get_contents($file->getPathname()));
            }
        }
    }

    /** @return array<string, TestRecord> by test file */
    public function readTestRecords(): array
    {
        $seconds = [];
        $junit = new \XMLReader();
        $junit->open($this->directory . '/junit.xml');
        while ($junit->read()) {
            if ($junit->nodeType === \XMLReader::ELEMENT && $junit->name === 'testcase') {
                $test = TestFiles::toPath((string) $junit->getAttribute('class'));
                $seconds[$test] = ($seconds[$test] ?? 0.0) + (float) $junit->getAttribute('time');
            }
        }

        $testRecords = [];
        foreach ($seconds as $test => $total) {
            $testRecords[$test] = new TestRecord($this->hash($test), $total);
        }

        return $testRecords;
    }

    private function readSourceCoverage(string $source, string $xml): SourceCoverage
    {
        $methods = $lines = [];
        $line = 0;
        $offset = 0;
        while (preg_match(self::EVENTS, $xml, $event, PREG_UNMATCHED_AS_NULL | PREG_OFFSET_CAPTURE, $offset) === 1) {
            $offset = $event[0][1] + strlen((string) $event[0][0]);
            if ($event['line'][0] !== null) {
                $line = (int) $event['line'][0];
            } elseif ($event['class'][0] !== null) {
                $lines[$event['class'][0]][$line] = $line;
            } elseif ((float) $event['coverage'][0] > 0) {
                $methods[(string) $event['method'][0]] = $event['start'][0] . '-' . $event['end'][0];
            }
        }

        $linesByTest = [];
        foreach ($lines as $testClass => $covered) {
            $linesByTest[TestFiles::toPath($testClass)] = LineRanges::format(array_values($covered));
        }

        return new SourceCoverage($this->hash($source), $methods, $linesByTest);
    }

    private function hash(string $file): string
    {
        return (string) sha1_file($this->backendDirectory . '/' . $file);
    }
}
