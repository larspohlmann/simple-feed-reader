<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest;

use App\Entity\Entry;
use App\Enum\RuleAction;
use App\Service\Library\Reading\CopyReadStatePropagator;
use App\Service\Library\Rule\Model\RuleMatchModel;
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

    /**
     * A muted entry inherits its copies' read too, uncounted, so the two counts never overlap.
     *
     * @param list<Entry> $created flushed
     *
     * @return int the created entries that do not count as unread: muted, or read through a copy
     */
    public function settle(array $created): int
    {
        $mutedIds = self::collectMutedIds($this->ruleMatcher->matchArrived($created));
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

    /**
     * @param list<RuleMatchModel> $matches
     *
     * @return array<int, int> keyed by entry id
     */
    private static function collectMutedIds(array $matches): array
    {
        $mutes = array_filter($matches, static fn (RuleMatchModel $match): bool => match ($match->rule->action) {
            RuleAction::Mute => true,
            RuleAction::Label => false,
        });

        return array_column($mutes, 'entryId', 'entryId');
    }
}
