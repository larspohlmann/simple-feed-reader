<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/**
 * Prepares the coverage Infection starts from, and keeps the committed map up to date (#3244). Only the tests of files
 * that changed since the map was updated run; the map knows the rest.
 */
final readonly class InfectionCoverage
{
    private const string REPORT_DIRECTORY = '/var/infection-coverage';
    private const string MAP_DIRECTORY = '/tests/CoverageMap/data';

    private CoverageMapStore $mapStore;

    public function __construct(private string $backendDirectory, private BranchChanges $changes)
    {
        $mapDirectory = $backendDirectory . self::MAP_DIRECTORY;
        $this->mapStore = new CoverageMapStore($mapDirectory, $backendDirectory, $changes->branch);
    }

    public function updateMap(): void
    {
        $map = $this->mapStore->read();
        $tests = $this->selectTests($map);
        if ($tests === [] && $this->findGap($map)->isEmpty()) {
            echo "The coverage map is up to date.\n";
            $this->reportToInfection($map);

            return;
        }
        $this->runAndStore($map, $tests);
    }

    /** Before a pull request, as its SQLite leg; also covers what the map cannot see, such as new packages. */
    public function runEveryTest(): void
    {
        $this->runAndStore($this->mapStore->read(), []);
    }

    /** On GitHub: the committed map stays as it is, and what it lacks is collected for this run only. */
    public function reuseMap(): void
    {
        $map = $this->mapStore->read();
        $gap = $this->findGap($map);
        if (!$gap->isEmpty()) {
            echo 'The coverage map lacks the current state of ', $gap->format(), ".\n";
            // Some #[CoversClass] targets lie outside the narrowed source, which PHPUnit warns about.
            $warnings = '--do-not-fail-on-phpunit-warning';
            $map = $this->runTests($map, $this->selectTests($map), $this->changes->sources, $warnings);
        }
        $this->reportToInfection($map);
    }

    /** @param list<string> $tests every test when empty */
    private function runAndStore(CoverageMap $map, array $tests): void
    {
        ThrowawayRedis::provide();
        $updated = $this->runTests($map, $tests, []);
        $this->mapStore->write($updated);
        echo 'Updated backend', self::MAP_DIRECTORY, ": commit it with the branch.\n";
        $this->reportToInfection($updated);
    }

    /** On develop, at a release: for the branches deleted from origin. */
    public function foldBranches(): void
    {
        $this->mapStore->foldBranches(BranchChanges::listBranchesOnOrigin());
    }

    private function findGap(CoverageMap $map): MapGap
    {
        return MapGap::between($map, $this->changes, $this->backendDirectory);
    }

    /** @return list<string> */
    private function selectTests(CoverageMap $map): array
    {
        $gap = $this->findGap($map);
        $reaching = $map->findTestsReaching([...$gap->sources, ...$this->changes->deletedSources]);
        $existing = array_filter($reaching, fn (string $test) => is_file($this->backendDirectory . '/' . $test));

        return array_values(array_unique([...$existing, ...$gap->tests]));
    }

    /**
     * @param list<string> $tests   every test when empty
     * @param list<string> $sources the src files to cover, all of src when empty
     */
    private function runTests(CoverageMap $map, array $tests, array $sources, string ...$options): CoverageMap
    {
        $this->clearReport();
        new RunConfiguration($this->backendDirectory)->write($tests, $sources);
        $report = $this->backendDirectory . self::REPORT_DIRECTORY;
        $command = [
            PHP_BINARY, '-d', 'pcov.enabled=1', 'vendor/bin/paratest', '--configuration', RunConfiguration::FILE,
            '--order-by=random', '--coverage-xml', $report . '/coverage-xml', '--log-junit', $report . '/junit.xml',
            ...$options,
        ];
        passthru(implode(' ', array_map(escapeshellarg(...), $command)), $exitCode);
        if ($exitCode !== 0) {
            throw new \RuntimeException('The tests failed, so there is no coverage for Infection.');
        }

        return new CoverageMapUpdate($this->changes, $this->backendDirectory)
            ->apply($map, new CoverageReport($report, $this->backendDirectory));
    }

    private function reportToInfection(CoverageMap $map): void
    {
        $this->clearReport();
        new InfectionReport($map, $this->backendDirectory)
            ->write($this->changes->sources, $this->backendDirectory . self::REPORT_DIRECTORY);
    }

    /** PHPUnit leaves the coverage of files that no longer exist. */
    private function clearReport(): void
    {
        exec('rm -rf ' . escapeshellarg($this->backendDirectory . self::REPORT_DIRECTORY));
    }
}
