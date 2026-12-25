<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/**
 * The committed map: a base, and a directory per branch with what that branch adds. Branches never write the base, so
 * two of them cannot conflict; the release folds the directories of deleted branches into it.
 */
final readonly class CoverageMapStore
{
    private const string BASE = '/base';
    private const string BRANCHES = '/branches/';

    public function __construct(private string $directory, private string $backendDirectory, private string $branch)
    {
    }

    public function read(): CoverageMap
    {
        return $this->combine($this->listBranchDirectories());
    }

    public function write(CoverageMap $map): void
    {
        $ownDirectory = $this->buildBranchDirectory($this->branch);
        $others = $this->combine(array_diff($this->listBranchDirectories(), [$ownDirectory]));

        new CoverageMapFiles($ownDirectory)->write($map->withoutEntriesOf($others));
    }

    /**
     * Covered lines serve the branch that changed the file only, so the base does without them.
     *
     * @param list<string> $existingBranches those that may still write their directory
     */
    public function foldBranches(array $existingBranches): void
    {
        $existing = array_map($this->buildBranchDirectory(...), $existingBranches);
        $deleted = array_diff($this->listBranchDirectories(), $existing);
        $map = $this->combine($deleted)->withFilesIn($this->backendDirectory);
        new CoverageMapFiles($this->directory . self::BASE)
            ->write(new CoverageMap($map->reachingTests, $map->testRecords));
        foreach ($deleted as $directory) {
            exec('rm -rf ' . escapeshellarg($directory));
        }
    }

    private function buildBranchDirectory(string $branch): string
    {
        return $this->directory . self::BRANCHES . preg_replace('/[^\w.-]+/', '-', $branch);
    }

    /** @param array<string> $branchDirectories */
    private function combine(array $branchDirectories): CoverageMap
    {
        $maps = array_map(
            static fn (string $directory) => new CoverageMapFiles($directory)->read(),
            array_values([$this->directory . self::BASE, ...$branchDirectories]),
        );

        return new CoverageMapOverlay($this->backendDirectory)->combine(...$maps);
    }

    /** @return list<string> */
    private function listBranchDirectories(): array
    {
        return glob($this->directory . self::BRANCHES . '*', GLOB_ONLYDIR) ?: [];
    }
}
