<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Entry;

/** One row of the entry list: the shared Entry plus the caller's subscription to it and marks on it. */
final readonly class EntryListRow
{
    public function __construct(
        public Entry $entry,
        public EntryListRowSubscription $subscription,
        public EntryListRowMarks $marks,
        /**
         * The subscription's watermark, already folded into marks->isHidden; carried so EntryStateResolver can record
         * when it hid the entry.
         */
        public ?\DateTimeImmutable $markedReadUntil,
        /** @var list<self> */
        public array $duplicates = [],
        public EntryListRowEnrichment $enrichment = new EntryListRowEnrichment(),
        /** @var list<self> */
        public array $foldedShares = [],
    ) {
    }

    /**
     * @param list<self> $rows
     *
     * @return list<int>
     */
    public static function collectEntryIds(array $rows): array
    {
        return array_map(static fn (self $row): int => $row->entry->requireId(), $rows);
    }

    /** Whether the row's feed publishes articles, rather than a social network's posts. */
    public function isFromAnOutlet(): bool
    {
        return $this->entry->getFeed()->isFromAnOutlet();
    }

    /** The given hash as the row's key, else one no other row shares. */
    public function keyBy(?string $hash): string
    {
        return $hash ?? 'entry ' . $this->entry->requireId();
    }

    /** @return list<string> two rows sharing one are copies */
    public function collectCopyKeys(): array
    {
        $keys = [
            'url' => $this->entry->getLocation()->getUrlHash(),
            'item' => $this->entry->getCanonicalItemId(),
            'crossPost' => $this->entry->getCanonicalItem()?->getCrossPostHash(),
        ];
        $copyKeys = [];
        foreach ($keys as $kind => $key) {
            if ($key !== null) {
                $copyKeys[] = $kind . ':' . $key;
            }
        }

        return $copyKeys;
    }

    /**
     * @param list<self> $duplicates the in-scope copies this row collapsed
     */
    #[\NoDiscard]
    public function withDuplicates(array $duplicates): self
    {
        return clone($this, ['duplicates' => $duplicates]);
    }

    /**
     * @param list<self> $foldedShares the posts that share this row's article, folded under it
     */
    #[\NoDiscard]
    public function withFoldedShares(array $foldedShares): self
    {
        return clone($this, ['foldedShares' => $foldedShares]);
    }

    /**
     * This row, its duplicates and its folded shares, each given the enrichment of its own entry.
     *
     * @param array<int, EntryListRowEnrichment> $enrichmentsByEntryId
     */
    #[\NoDiscard]
    public function enrichedFrom(array $enrichmentsByEntryId): self
    {
        return clone($this, [
            'duplicates' => self::enrichEach($this->duplicates, $enrichmentsByEntryId),
            'foldedShares' => self::enrichEach($this->foldedShares, $enrichmentsByEntryId),
            'enrichment' => $enrichmentsByEntryId[$this->entry->requireId()],
        ]);
    }

    /**
     * @param list<self>                         $rows
     * @param array<int, EntryListRowEnrichment> $enrichmentsByEntryId
     *
     * @return list<self>
     */
    private static function enrichEach(array $rows, array $enrichmentsByEntryId): array
    {
        return array_map(static fn (self $row): self => $row->enrichedFrom($enrichmentsByEntryId), $rows);
    }
}
