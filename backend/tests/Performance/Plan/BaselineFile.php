<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class BaselineFile
{
    /** @return array<string, array<string, BaselineEntry>> scenario => statement key => entry */
    public static function read(string $path): array
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException('Cannot read the baseline file ' . $path);
        }

        /** @var array<string, array<string, array{fingerprint: string, plan: array{tables: list<array{table: string, accessType: string, key: string|null, usedKeyParts: list<string>, rowsExaminedPerScan: int}>, usingFilesort: bool, usingTemporaryTable: bool}}>> $document */
        $document = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        $scenarios = [];
        foreach ($document as $scenario => $entries) {
            foreach ($entries as $key => $entry) {
                $scenarios[$scenario][$key] = BaselineEntry::fromArray($entry);
            }
        }

        return $scenarios;
    }

    /** @param array<string, array<string, BaselineEntry>> $scenarios */
    public static function write(string $path, array $scenarios): void
    {
        ksort($scenarios);
        $document = [];
        foreach ($scenarios as $scenario => $entries) {
            ksort($entries);
            $document[$scenario] = array_map(
                static fn (BaselineEntry $entry): array => $entry->toArray(),
                $entries,
            );
        }

        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($path, $json . "\n") === false) {
            throw new \RuntimeException('Cannot write the baseline file ' . $path);
        }
    }
}
