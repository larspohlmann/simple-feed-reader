<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class BaselineMerge
{
    /**
     * @param array<string, array<string, BaselineEntry>> $recorded scenario => statement key => entry
     * @param array<string, array<string, BaselineEntry>> $run
     * @return array<string, array<string, BaselineEntry>>
     */
    public static function mergeRuns(array $recorded, array $run): array
    {
        foreach ($run as $scenario => $entries) {
            $recorded[$scenario] ??= [];
            foreach ($entries as $key => $entry) {
                $known = $recorded[$scenario][$key] ?? null;
                $recorded[$scenario][$key] = $known === null ? $entry : $known->withEntry($entry);
            }
        }

        return $recorded;
    }
}
