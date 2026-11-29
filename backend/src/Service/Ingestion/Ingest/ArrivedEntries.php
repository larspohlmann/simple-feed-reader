<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest;

use App\Entity\Entry;
use App\Service\Library\Mute\MutedEntryMatcher;
use App\Service\Library\Reading\CopyReadStatePropagator;
use App\Service\Library\Search\EntryIndexer;

/**
 * What every entry that has just arrived needs once the flush gave it its id: mutes, the index, its copies' read. Mutes
 * come first: the index call is slow, and a list read during it would show an entry that then vanishes.
 */
final readonly class ArrivedEntries
{
    public function __construct(
        private EntryIndexer $indexer,
        private CopyReadStatePropagator $copyReadStates,
        private MutedEntryMatcher $mutedEntryMatcher,
    ) {
    }

    /**
     * A muted entry inherits its copies' read too, uncounted, so the two counts never overlap.
     *
     * @param list<Entry> $created flushed
     *
     * @return int the created entries that do not count as unread: muted, or read through a copy
     */
    public function settle(array $created): int
    {
        $mutedIds = array_flip($this->mutedEntryMatcher->matchArrived($created));
        $this->indexer->index($created);
        $muted = [];
        $unmuted = [];
        foreach ($created as $entry) {
            if (isset($mutedIds[$entry->requireId()])) {
                $muted[] = $entry;
            } else {
                $unmuted[] = $entry;
            }
        }
        $this->copyReadStates->inheritRead($muted);

        return \count($muted) + $this->copyReadStates->inheritRead($unmuted);
    }
}
