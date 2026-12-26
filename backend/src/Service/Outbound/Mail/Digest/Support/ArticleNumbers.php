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
        $lowerIds = [];
        $entryIdByKey = [];
        foreach ($copyKeysByEntry as $entryId => $copyKeys) {
            $lowerIds[$entryId] = $entryId;
            foreach ($copyKeys as $copyKey) {
                $entryIdByKey[$copyKey] ??= $entryId;
                $left = self::findLowestId($lowerIds, $entryId);
                $right = self::findLowestId($lowerIds, $entryIdByKey[$copyKey]);
                $lowerIds[max($left, $right)] = min($left, $right);
            }
        }

        $numbers = [];
        foreach (array_keys($copyKeysByEntry) as $entryId) {
            $numbers[$entryId] = self::findLowestId($lowerIds, $entryId);
        }

        return $numbers;
    }

    /** @param array<int, int> $lowerIds by entry id, a lower id of the same article, or its own for the lowest */
    private static function findLowestId(array &$lowerIds, int $entryId): int
    {
        while ($lowerIds[$entryId] !== $entryId) {
            $lowerIds[$entryId] = $lowerIds[$lowerIds[$entryId]];
            $entryId = $lowerIds[$entryId];
        }

        return $entryId;
    }
}
