<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Support;

final class ArticleNumbers
{
    private function __construct()
    {
    }

    /**
     * @param array<int, list<string>> $copyKeysByEntry
     *
     * @return array<int, int> by entry id, the lowest id among the entries it shares a key with, directly or not
     */
    public static function assign(array $copyKeysByEntry): array
    {
        $numbers = [];
        $entryIdByKey = [];
        foreach ($copyKeysByEntry as $entryId => $copyKeys) {
            $numbers[$entryId] = $entryId;
            foreach ($copyKeys as $copyKey) {
                $entryIdByKey[$copyKey] ??= $entryId;
                $numbers = self::join($numbers, $numbers[$entryId], $numbers[$entryIdByKey[$copyKey]]);
            }
        }

        return $numbers;
    }

    /**
     * @param array<int, int> $numbers
     *
     * @return array<int, int>
     */
    private static function join(array $numbers, int $left, int $right): array
    {
        if ($left === $right) {
            return $numbers;
        }

        $kept = min($left, $right);
        $dropped = max($left, $right);

        return array_map(static fn (int $number): int => $number === $dropped ? $kept : $number, $numbers);
    }
}
