<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;

/**
 * Which copies a read-state spread reaches: a predicate over the `copy` entry rows, with its bound values. A semi-join
 * on the sources' shared key selects a copy several sources share once, so the spread needs no DISTINCT.
 */
final readonly class CopySelection
{
    /**
     * @param list<int>                                $sourceIds the entries, feeds or copies the copies are found from
     * @param array<string, mixed>                     $parameters
     * @param array<string, ArrayParameterType|string> $types
     */
    private function __construct(
        public string $predicate,
        private array $sourceIds,
        public array $parameters,
        public array $types,
    ) {
    }

    /** @param list<int> $entryIds */
    public static function fromItemSources(array $entryIds): self
    {
        return self::fromSourceEntries('canonical_item_id', $entryIds);
    }

    /**
     * Every entry at the address, item or not: the list collapse groups by address alone.
     *
     * @param list<int> $entryIds
     */
    public static function fromAddressSources(array $entryIds): self
    {
        return self::fromSourceEntries('url_hash', $entryIds);
    }

    /** @param list<int> $copyIds */
    public static function fromCopyIds(array $copyIds): self
    {
        return new self(
            'copy.id IN (:copies)',
            $copyIds,
            ['copies' => $copyIds],
            ['copies' => ArrayParameterType::INTEGER],
        );
    }

    /** @param list<int> $feedIds */
    public static function fromSweptFeeds(array $feedIds, \DateTimeImmutable $until): self
    {
        return new self(
            'copy.canonical_item_id IN (SELECT source.canonical_item_id FROM entry source'
            . ' WHERE source.canonical_item_id IS NOT NULL AND source.feed_id IN (:feeds)'
            . ' AND source.effective_date <= :until)',
            $feedIds,
            ['feeds' => $feedIds, 'until' => $until],
            ['feeds' => ArrayParameterType::INTEGER, 'until' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function isEmpty(): bool
    {
        return $this->sourceIds === [];
    }

    /** @param list<int> $entryIds */
    private static function fromSourceEntries(string $sharedColumn, array $entryIds): self
    {
        return new self(
            sprintf(
                'copy.%1$s IN (SELECT source.%1$s FROM entry source WHERE source.id IN (:sources))'
                . ' AND copy.id NOT IN (:sources)',
                $sharedColumn,
            ),
            $entryIds,
            ['sources' => $entryIds],
            ['sources' => ArrayParameterType::INTEGER],
        );
    }
}
