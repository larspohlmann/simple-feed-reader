<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Entity\Entry;
use App\Repository\MutedEntryRepository;

/** A favourite, keep, like, vote, share or label lifts a mute, so it changes a page only when it touches a muted entry. */
final readonly class MuteExemptionWrites
{
    public function __construct(
        private MutedEntryRepository $mutedEntries,
        private ReaderWrites $readerWrites,
    ) {
    }

    public function recordExemptionChange(int $userId, Entry $entry): void
    {
        if ($this->mutedEntries->hasMutedEntryOrItemCopy($userId, $entry->requireId(), $entry->getCanonicalItemId())) {
            $this->readerWrites->recordReaderWide($userId);
        }
    }

    /** Asks before the label goes, as its entries are found through it, and records once the removal committed. */
    public function recordLabelRemoval(int $userId, int $labelId, \Closure $removeLabel): void
    {
        $isExempting = $this->mutedEntries->hasMutedWithLabel($userId, $labelId);
        $removeLabel();
        if ($isExempting) {
            $this->readerWrites->recordReaderWide($userId);
        }
    }
}
