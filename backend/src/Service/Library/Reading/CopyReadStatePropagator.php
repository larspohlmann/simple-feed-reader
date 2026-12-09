<?php

declare(strict_types=1);

namespace App\Service\Library\Reading;

use App\Entity\Entry;
use App\Enum\CopyReadChange;
use App\Repository\EntryReadMarkRepository;
use App\Repository\ReadMarking;
use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;
use App\Service\Library\Reading\Model\EntryStateChangeModel;
use Psr\Clock\ClockInterface;

/**
 * Keeps the copies of one item reading alike at write time: a read, un-read, view or un-view spreads to the user's
 * other copies, and a copy that arrives later inherits the read. An article without an item shares its read state
 * by address only through a single toggle: an address leg of the All sweep took over a second (#2404).
 */
final readonly class CopyReadStatePropagator
{
    public function __construct(
        private EntryReadMarkRepository $readMarks,
        private ClockInterface $clock,
    ) {
    }

    /** @return list<RecordedEntryStateModel> the copies the change altered, as their states now read */
    public function spreadChange(int $userId, Entry $entry, EntryStateChangeModel $change): array
    {
        $marking = new ReadMarking($userId, $this->clock->now());
        $states = [];
        foreach (self::collectCopyChanges($change) as $copyChange) {
            $copyIds = $this->spreadToCopies($copyChange, $marking, $entry);
            $states = [...$states, ...self::buildRecordedStates($copyChange, $copyIds)];
        }

        return $states;
    }

    /**
     * @param list<int> $entryIds one batch
     *
     * @return list<RecordedEntryStateModel> the copies the read altered, as their states now read
     */
    public function spreadRead(int $userId, array $entryIds): array
    {
        $copyIds = $this->readMarks->spreadToItemCopies(
            CopyReadChange::Read,
            new ReadMarking($userId, $this->clock->now()),
            $entryIds,
        );

        return self::buildRecordedStates(CopyReadChange::Read, $copyIds);
    }

    /** @param list<int> $feedIds */
    public function spreadSweep(int $userId, array $feedIds, \DateTimeImmutable $until): void
    {
        $this->readMarks->spreadReadFromFeedsUntil(new ReadMarking($userId, $this->clock->now()), $feedIds, $until);
    }

    /**
     * @param list<Entry> $created flushed, so each has its id
     *
     * @return int the read states inherited
     */
    public function inheritRead(array $created): int
    {
        $linkedIds = [];
        foreach ($created as $entry) {
            if (null !== $entry->getCanonicalItemId()) {
                $linkedIds[] = $entry->requireId();
            }
        }

        return $this->readMarks->inheritReadFromItemCopies($linkedIds, $this->clock->now());
    }

    /** @return list<int> the copies the change altered */
    private function spreadToCopies(CopyReadChange $copyChange, ReadMarking $marking, Entry $entry): array
    {
        if (null !== $entry->getCanonicalItemId()) {
            return $this->readMarks->spreadToItemCopies($copyChange, $marking, [$entry->requireId()]);
        }
        if (null !== $entry->getLocation()->getUrlHash()) {
            return $this->readMarks->spreadToAddressCopies($copyChange, $marking, [$entry->requireId()]);
        }

        return [];
    }

    /**
     * Must match the flags EntryReadMarkRepository::buildFlagColumns() writes; an un-view leaves the copy's read alone.
     *
     * @param list<int> $copyIds
     *
     * @return list<RecordedEntryStateModel>
     */
    private static function buildRecordedStates(CopyReadChange $change, array $copyIds): array
    {
        [$isHidden, $isViewed] = match ($change) {
            CopyReadChange::Read => [true, false],
            CopyReadChange::Unread => [false, false],
            CopyReadChange::Viewed => [true, true],
            CopyReadChange::Unviewed => [null, false],
        };

        return array_map(
            static fn (int $copyId): RecordedEntryStateModel => new RecordedEntryStateModel(
                $copyId,
                $isHidden,
                $isViewed,
            ),
            $copyIds,
        );
    }

    /** @return list<CopyReadChange> */
    private static function collectCopyChanges(EntryStateChangeModel $change): array
    {
        $copyChanges = [];
        if (null !== $change->isHidden) {
            $copyChanges[] = CopyReadChange::fromHidden($change->isHidden);
        }
        if (null !== $change->isViewed) {
            $copyChanges[] = CopyReadChange::fromViewed($change->isViewed);
        }

        return $copyChanges;
    }
}
