<?php

declare(strict_types=1);

namespace App\Service\Library\SavedPosts;

use App\Entity\BackedUpReadMark;
use App\Entity\Entry;
use App\Entity\EntryMarks;
use App\Entity\EntryShare;
use App\Entity\EntryState;
use App\Repository\EntryLabelRemovalRepository;
use App\Repository\EntryLabelRepository;
use App\Repository\EntryShareRepository;
use App\Repository\EntryStateRepository;
use App\Repository\RuleLabelRepository;
use Doctrine\ORM\EntityManagerInterface;

final readonly class SavedStateMover
{
    public function __construct(
        private EntryStateRepository $entryStates,
        private EntryShareRepository $entryShares,
        private EntryLabelRepository $entryLabels,
        private EntryLabelRemovalRepository $entryLabelRemovals,
        private RuleLabelRepository $ruleLabels,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @param array<int, int> $targetByEntryId */
    public function move(int $userId, array $targetByEntryId): void
    {
        if ([] === $targetByEntryId) {
            return;
        }
        $this->entityManager->wrapInTransaction(function () use ($userId, $targetByEntryId): void {
            $this->moveStates($userId, $targetByEntryId);
            $this->moveShares($userId, $targetByEntryId);
            $this->moveLabels($userId, $targetByEntryId);
        });
    }

    /**
     * A source without a state gives its target none: a row without a read mark would beat the feed's mark-all-read.
     *
     * @param non-empty-array<int, int> $targetByEntryId
     */
    private function moveStates(int $userId, array $targetByEntryId): void
    {
        $sources = $this->entryStates->forUserByEntryIds($userId, array_keys($targetByEntryId));
        $targetBySourceId = array_intersect_key($targetByEntryId, $sources);
        foreach ($targetBySourceId as $entryId => $targetId) {
            $this->entryStates->ensureRow($userId, $targetId, self::findHiddenSince($sources[$entryId]));
        }
        $targets = $this->entryStates->forUserByEntryIds($userId, array_values($targetBySourceId));
        foreach ($targetBySourceId as $entryId => $targetId) {
            self::merge($sources[$entryId], $targets[$targetId]);
        }
    }

    /** @param non-empty-array<int, int> $targetByEntryId */
    private function moveShares(int $userId, array $targetByEntryId): void
    {
        $sources = $this->entryShares->forUserByEntryIds($userId, array_keys($targetByEntryId));
        if ([] === $sources) {
            return;
        }
        $targets = $this->entryShares->forUserByEntryIds($userId, array_values($targetByEntryId));
        foreach ($sources as $entryId => $source) {
            $targetId = $targetByEntryId[$entryId];
            $targets[$targetId] = $this->shareOnto($source, $targets[$targetId] ?? null, $targetId);
            $this->entityManager->remove($source);
        }
    }

    /**
     * The rule rows go last: which labels stay a rule's is read from those of the sources, and where the reader set a
     * label by hand no mark is left to keep them out.
     *
     * @param non-empty-array<int, int> $targetByEntryId
     */
    private function moveLabels(int $userId, array $targetByEntryId): void
    {
        $this->ruleLabels->lockForMove($userId, $targetByEntryId);
        $this->entryLabelRemovals->moveToEntries($userId, $targetByEntryId);
        $this->entryLabels->moveToEntries($userId, $targetByEntryId);
        $this->entryLabelRemovals->forgetWhereLabelledByHand(
            $userId,
            array_values(array_unique($targetByEntryId)),
        );
        $this->ruleLabels->moveToEntries($userId, $targetByEntryId);
    }

    private function shareOnto(EntryShare $source, ?EntryShare $target, int $targetId): EntryShare
    {
        if (null !== $target) {
            if ($source->getSharedAt() > $target->getSharedAt()) {
                $target->reshare($source->getSharedAt());
            }

            return $target;
        }
        $targetEntry = $this->entityManager->getReference(Entry::class, $targetId)
            ?? throw new \LogicException('A rescued entry has no reference.');
        $moved = new EntryShare($source->getUser(), $targetEntry, $source->getSharedAt());
        $this->entityManager->persist($moved);

        return $moved;
    }

    private static function findHiddenSince(EntryState $source): ?\DateTimeImmutable
    {
        return $source->isHidden() ? $source->getHiddenAt() : null;
    }

    private static function merge(EntryState $source, EntryState $target): void
    {
        self::moveMarks($source, $target);
        self::copyReading($source, $target);
    }

    private static function moveMarks(EntryState $source, EntryState $target): void
    {
        $target->replaceMarks($target->marks()->withMergedFrom($source->marks()));
        $source->replaceMarks(EntryMarks::none());
    }

    private static function copyReading(EntryState $source, EntryState $target): void
    {
        if ($source->isHidden() && !$target->isHidden()) {
            $target->restoreReadMark(new BackedUpReadMark(true, $source->getHiddenAt()));
        }
        $viewedAt = $source->getViewedAt();
        if (null !== $viewedAt) {
            $target->markViewed($viewedAt);
        }
    }
}
