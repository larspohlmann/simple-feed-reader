<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/** The changed files the map does not know in their current state. Infection skips lines it finds no coverage for. */
final readonly class MapGap
{
    /**
     * @param list<string> $sources
     * @param list<string> $tests
     */
    private function __construct(public array $sources, public array $tests)
    {
    }

    public static function between(CoverageMap $map, BranchChanges $changes, string $backendDirectory): self
    {
        $isCurrent = static fn (string $file, ?string $recordedHash) => $recordedHash !== null
            && $recordedHash === sha1_file($backendDirectory . '/' . $file);
        $isCovered = static function (string $source) use ($map, $backendDirectory, $isCurrent): bool {
            $coverage = $map->sourceCoverages[$source] ?? null;
            $exists = static fn (string $test) => is_file($backendDirectory . '/' . $test);

            return $isCurrent($source, $coverage?->sourceHash)
                && array_all(array_keys($coverage->linesByTest ?? []), $exists);
        };

        return new self(
            array_values(array_filter($changes->sources, static fn (string $source) => !$isCovered($source))),
            array_values(array_filter(
                $changes->tests,
                static fn (string $test) => !$isCurrent($test, ($map->testRecords[$test] ?? null)?->testHash),
            )),
        );
    }

    public function isEmpty(): bool
    {
        return $this->sources === [] && $this->tests === [];
    }

    public function format(): string
    {
        return implode(', ', [...$this->sources, ...$this->tests]);
    }
}
