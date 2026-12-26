<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Entity\Entry;
use App\Repository\MutedEntryRepository;

/**
 * A favourite, keep, like, vote, share or label set by hand lifts a mute and shows an entry with a trait its reader
 * hides, so it changes a page only when it touches such an entry or a muted one, or a copy of either.
 */
final readonly class MuteExemptionWrites
{
    public function __construct(
        private MutedEntryRepository $mutedEntries,
        private ReaderWrites $readerWrites,
    ) {
    }

    public function recordExemptionChange(int $userId, Entry $entry): void
    {
        if (
            $this->mutedEntries->hasUnwantedEntryOrItemCopy(
                $userId,
                $entry->requireId(),
                $entry->getCanonicalItemId(),
            )
        ) {
            $this->readerWrites->recordReaderWide($userId);
        }
    }

    /** Ask before the label goes, as its entries are found through it. */
    public function hasExemptingLabel(int $userId, int $labelId): bool
    {
        return $this->mutedEntries->hasUnwantedLabeledByHand($userId, $labelId);
    }

    public function recordLabelRemoved(int $userId): void
    {
        $this->readerWrites->recordReaderWide($userId);
    }
}
