<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest;

use App\Entity\Entry;
use App\Service\Library\Reading\CopyReadStatePropagator;
use App\Service\Library\Rule\RuleMatcher;
use App\Service\Library\Search\EntryIndexer;

/**
 * What every entry that has just arrived needs once the flush gave it its id: the rules, the index, its copies' read.
 * The rules come first: the index call is slow, and a list read during it would show a muted entry that then vanishes.
 */
final readonly class ArrivedEntries
{
    public function __construct(
        private EntryIndexer $indexer,
        private CopyReadStatePropagator $copyReadStates,
        private RuleMatcher $ruleMatcher,
    ) {
    }

    /** @param list<Entry> $created flushed */
    public function settle(array $created): void
    {
        $this->ruleMatcher->matchArrived($created);
        $this->indexer->index($created);
        $this->copyReadStates->inheritRead($created);
    }
}
