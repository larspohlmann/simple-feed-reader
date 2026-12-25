<?php

/**
 * composer infection:coverage                  runs the tests of what changed since the last run, updates the map
 * composer infection:coverage -- --every-test  runs every test, updates the map
 * composer infection:coverage -- --reuse-map   leaves the map as it is (CI)
 * composer infection:coverage -- --fold        moves deleted branches' entries into the base (develop only)
 *
 * INFECTION_DIFF_BASE overrides the branch the changed files are diffed against (default origin/develop).
 */

declare(strict_types=1);

use App\Tests\CoverageMap\BranchChanges;
use App\Tests\CoverageMap\InfectionCoverage;

$backendDirectory = dirname(__DIR__);
chdir($backendDirectory);
require $backendDirectory . '/vendor/autoload.php';

try {
    $changes = BranchChanges::fromGit((string) (getenv('INFECTION_DIFF_BASE') ?: 'origin/develop'));
    $coverage = new InfectionCoverage($backendDirectory, $changes);
    match ($argv[1] ?? '') {
        '' => $coverage->updateMap(),
        '--every-test' => $coverage->runEveryTest(),
        '--reuse-map' => $coverage->reuseMap(),
        '--fold' => $coverage->foldBranches(),
        default => throw new RuntimeException('Unknown option ' . $argv[1]),
    };
} catch (RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
