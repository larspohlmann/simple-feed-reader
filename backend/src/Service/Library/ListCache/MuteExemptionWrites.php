<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache;

use App\Entity\Entry;
use App\Repository\EntryLabelRepository;
use App\Repository\MutedEntryRepository;
use App\Repository\ReadingSettingsRepository;

/**
 * A favourite, keep, like, vote, share or label set by hand lifts a mute and shows a Short its reader hides, so it
 * changes a page only when it touches a muted entry or such a Short.
 */
final readonly class MuteExemptionWrites
{
    public function __construct(
        private MutedEntryRepository $mutedEntries,
        private ReadingSettingsRepository $readingSettings,
        private EntryLabelRepository $entryLabels,
        private ReaderWrites $readerWrites,
    ) {
    }

    public function recordExemptionChange(int $userId, Entry $entry): void
    {
        if (
            $this->isHiddenShort($userId, $entry)
            || $this->mutedEntries->hasMutedEntryOrItemCopy($userId, $entry->requireId(), $entry->getCanonicalItemId())
        ) {
            $this->readerWrites->recordReaderWide($userId);
        }
    }

    /** Ask before the label goes, as its entries are found through it. */
    public function hasExemptingLabel(int $userId, int $labelId): bool
    {
        return $this->mutedEntries->hasMutedWithLabel($userId, $labelId)
            || ($this->readingSettings->isHidingShorts($userId) && $this->entryLabels->hasShortLabeledByHand($labelId));
    }

    public function recordLabelRemoved(int $userId): void
    {
        $this->readerWrites->recordReaderWide($userId);
    }

    private function isHiddenShort(int $userId, Entry $entry): bool
    {
        return $entry->getLocation()->isShort() && $this->readingSettings->isHidingShorts($userId);
    }
}
