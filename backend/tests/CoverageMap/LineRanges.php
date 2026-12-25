<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/** Line numbers as one short string: `5-9,12`. */
final readonly class LineRanges
{
    /** @param non-empty-list<int> $lines */
    public static function format(array $lines): string
    {
        sort($lines);
        $ranges = [];
        $start = $end = $lines[0];
        foreach (array_unique($lines) as $line) {
            if ($line > $end + 1) {
                $ranges[] = self::formatRange($start, $end);
                $start = $line;
            }
            $end = $line;
        }
        $ranges[] = self::formatRange($start, $end);

        return implode(',', $ranges);
    }

    /** @return list<int> */
    public static function parse(string $ranges): array
    {
        $lines = [];
        foreach (explode(',', $ranges) as $range) {
            $bounds = array_map(intval(...), explode('-', $range));
            array_push($lines, ...range($bounds[0], $bounds[1] ?? $bounds[0]));
        }

        return $lines;
    }

    private static function formatRange(int $start, int $end): string
    {
        return $start === $end ? (string) $start : $start . '-' . $end;
    }
}
