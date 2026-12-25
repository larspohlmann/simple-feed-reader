<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/**
 * Writes the coverage of the changed src files the way PHPUnit reports it, reduced to what Infection reads: covered
 * lines, method ranges, and each test's file and time.
 */
final readonly class InfectionReport
{
    private const string XML_NAMESPACE = 'https://schema.phpunit.de/coverage/1.0';
    /**
     * Ten busy local workers take about twice as long per test as GitHub's four. Infection skips a mutant whose tests
     * add up to more than its timeout, so uncorrected times would drop mutants from the gate.
     */
    private const float LOCAL_SLOWDOWN = 2.0;

    public function __construct(private CoverageMap $map, private string $backendDirectory)
    {
    }

    /** @param list<string> $sources */
    public function write(array $sources, string $directory): void
    {
        $coverages = array_intersect_key($this->map->sourceCoverages, array_flip($sources));
        foreach ($coverages as $source => $coverage) {
            $this->writeXml(
                $directory . '/coverage-xml/' . $this->buildHref($source),
                fn (\XMLWriter $xml) => $this->writeSource($xml, $source, $coverage),
            );
        }
        $this->writeXml(
            $directory . '/coverage-xml/index.xml',
            fn (\XMLWriter $xml) => $this->writeIndex($xml, $coverages),
        );
        $this->writeXml($directory . '/junit.xml', fn (\XMLWriter $xml) => $this->writeJunit($xml, $coverages));
    }

    /** @param array<string, SourceCoverage> $coverages */
    private function writeIndex(\XMLWriter $xml, array $coverages): void
    {
        $isCovered = static fn (SourceCoverage $coverage) => $coverage->linesByTest !== [];
        $executed = count(array_filter($coverages, $isCovered));
        $xml->startElementNs(null, 'phpunit', self::XML_NAMESPACE);
        $xml->startElement('project');
        $xml->writeAttribute('source', $this->backendDirectory . '/src');
        $xml->startElement('directory');
        $this->writeTotals($xml, $executed);
        foreach (array_keys($coverages) as $source) {
            $xml->startElement('file');
            $xml->writeAttribute('href', $this->buildHref($source));
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endElement();
        $xml->endElement();
    }

    private function writeSource(\XMLWriter $xml, string $source, SourceCoverage $coverage): void
    {
        $xml->startElementNs(null, 'phpunit', self::XML_NAMESPACE);
        $xml->startElement('file');
        $xml->writeAttribute('name', basename($source));
        $xml->writeAttribute('path', substr(dirname($source), strlen('src')));
        $this->writeTotals($xml, count($coverage->linesByTest));
        $xml->startElement('class');
        foreach ($coverage->methods as $method => $range) {
            [$start, $end] = explode('-', $range) + [1 => $range];
            $xml->startElement('method');
            $xml->writeAttribute('name', $method);
            $xml->writeAttribute('start', $start);
            $xml->writeAttribute('end', $end);
            $xml->writeAttribute('coverage', '100');
            $xml->endElement();
        }
        $xml->endElement();
        $xml->startElement('coverage');
        foreach ($this->groupTestsByLine($coverage) as $line => $tests) {
            $xml->startElement('line');
            $xml->writeAttribute('nr', (string) $line);
            foreach ($tests as $test) {
                $xml->startElement('covered');
                $xml->writeAttribute('by', TestFiles::toClass($test) . '::test');
                $xml->endElement();
            }
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endElement();
        $xml->endElement();
    }

    /** @param array<string, SourceCoverage> $coverages */
    private function writeJunit(\XMLWriter $xml, array $coverages): void
    {
        $tests = array_merge(
            [],
            ...array_map(static fn (SourceCoverage $coverage) => $coverage->linesByTest, array_values($coverages)),
        );
        $xml->startElement('testsuites');
        foreach (array_keys($tests) as $test) {
            $xml->startElement('testsuite');
            $xml->writeAttribute('name', TestFiles::toClass($test));
            $xml->writeAttribute('file', $this->backendDirectory . '/' . $test);
            $seconds = ($this->map->testRecords[$test] ?? null)->seconds ?? 0.0;
            $xml->writeAttribute('time', (string) ($seconds / self::LOCAL_SLOWDOWN));
            $xml->endElement();
        }
        $xml->endElement();
    }

    /** Infection takes a report without an executed line for one without source code. */
    private function writeTotals(\XMLWriter $xml, int $executed): void
    {
        $xml->startElement('totals');
        $xml->startElement('lines');
        $xml->writeAttribute('executed', (string) $executed);
        $xml->writeAttribute('percent', $executed > 0 ? '100' : '0');
        $xml->endElement();
        $xml->endElement();
    }

    /** @return array<int, list<string>> */
    private function groupTestsByLine(SourceCoverage $coverage): array
    {
        $testsByLine = [];
        foreach ($coverage->linesByTest as $test => $ranges) {
            foreach (LineRanges::parse($ranges) as $line) {
                $testsByLine[$line][] = $test;
            }
        }
        ksort($testsByLine);

        return $testsByLine;
    }

    private function buildHref(string $source): string
    {
        return substr($source, strlen('src/')) . '.xml';
    }

    /** @param \Closure(\XMLWriter): void $writeContent */
    private function writeXml(string $path, \Closure $writeContent): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), recursive: true);
        }
        $xml = \XMLWriter::toUri($path);
        $xml->startDocument();
        $writeContent($xml);
        $xml->endDocument();
        $xml->flush();
    }
}
