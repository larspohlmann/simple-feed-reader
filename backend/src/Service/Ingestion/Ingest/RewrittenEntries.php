<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest;

use App\Entity\Entry;
use App\Service\Library\Mute\MutedEntryMatcher;
use App\Service\Library\Search\EntryIndexer;

/** What every stored entry whose title or summary was rewritten needs once the flush wrote it: the index, its mutes. */
final readonly class RewrittenEntries
{
    public function __construct(
        private EntryIndexer $indexer,
        private MutedEntryMatcher $mutedEntryMatcher,
    ) {
    }

    /** @param list<Entry> $rewritten flushed */
    public function settle(array $rewritten): void
    {
        $this->indexer->index($rewritten);
        $this->mutedEntryMatcher->rematch($rewritten);
    }
}
