<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Pass;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Repository\EntryCategoryRepository;
use App\Repository\EntryLabelRepository;
use App\Repository\EntryRepository;
use App\Repository\EntryShareRepository;
use App\Repository\EntryStateRepository;
use App\Repository\LinkCardRepository;
use App\Repository\SavedEntryOriginRepository;
use App\Service\Library\Label\Model\NamedLabelModel;
use App\Service\Operations\Backup\Dto\BackupLine\BackupTotals;
use App\Service\Operations\Backup\Dto\BackupLine\EntryLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryShareLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Model\BackedUpFeedModel;
use App\Service\Operations\Backup\Model\BackupPartModel;
use App\Service\Operations\Backup\Model\EntryCompanionsModel;
use Doctrine\ORM\EntityManagerInterface;

/** One export's walk over its subscribed feeds' entries, batched by keyset id; it keeps the running totals. */
final class BackupPartWalk
{
    private const int ENTRY_BATCH = 500;

    private int $totalEntries = 0;
    private int $totalEntryStates = 0;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly EntryRepository $entries,
        private readonly EntryStateRepository $entryStates,
        private readonly EntryShareRepository $entryShares,
        private readonly EntryLabelRepository $entryLabels,
        private readonly LinkCardRepository $linkCards,
        private readonly EntryCategoryRepository $entryCategories,
        private readonly SavedEntryOriginRepository $savedOrigins,
        private readonly BackupPartBuffer $buffer,
        private readonly int $userId,
    ) {
    }

    /**
     * @param array<int, BackedUpFeedModel> $feedsById
     *
     * @return \Generator<int, BackupPartModel>
     */
    public function entryParts(array $feedsById): \Generator
    {
        foreach ($feedsById as $feedId => $feed) {
            yield from $this->walkFeed($feedId, $feed);
        }

        if (!$this->buffer->isEmpty()) {
            yield $this->buffer->drainPart();
        }
    }

    public function partsWritten(): int
    {
        return $this->buffer->partsWritten();
    }

    public function totals(): BackupTotals
    {
        return new BackupTotals($this->totalEntries, $this->totalEntryStates);
    }

    /**
     * @return \Generator<int, BackupPartModel>
     */
    private function walkFeed(int $feedId, BackedUpFeedModel $feed): \Generator
    {
        $lastId = 0;
        do {
            $batch = $this->entries->findForFeedAfterId($feedId, $lastId, self::ENTRY_BATCH);
            yield from $this->bufferBatch($batch, $feed);
            $batchSize = \count($batch);
            $lastId = $this->pickLastId($batch, $lastId);
            $this->entityManager->clear();
        } while (self::ENTRY_BATCH === $batchSize);
    }

    /**
     * @param list<Entry> $batch
     *
     * @return \Generator<int, BackupPartModel>
     */
    private function bufferBatch(array $batch, BackedUpFeedModel $feed): \Generator
    {
        $entryIds = array_map(static fn (Entry $entry): int => $entry->requireId(), $batch);
        $statesByEntryId = $this->entryStates->forUserByEntryIds($this->userId, $entryIds);
        $sharedAtByEntryId = $this->entryShares->sharedAtByEntryIds($this->userId, $entryIds);
        $labelsByEntryId = $this->entryLabels->findHandLabelsByEntryIds($this->userId, $entryIds);
        $cardsByEntryId = $this->linkCards->contentsByEntryIds($entryIds);
        $categoriesByEntryId = $this->entryCategories->findDeclaredByEntryIds($entryIds);
        $originsByEntryId = $this->savedOrigins->originsByEntryIds($entryIds);

        foreach ($batch as $entry) {
            $sharedAt = $sharedAtByEntryId[$entry->requireId()] ?? null;
            if (null !== $sharedAt) {
                $this->buffer->addShare(EntryShareLine::fromEntry($entry, $sharedAt, $feed->url));
            }
            yield from $this->bufferLines(
                EntryLine::fromEntry($entry, $feed->url, new EntryCompanionsModel(
                    $cardsByEntryId[$entry->requireId()] ?? [],
                    $originsByEntryId[$entry->requireId()] ?? null,
                    $categoriesByEntryId[$entry->requireId()] ?? [],
                )),
                self::buildStateLine(
                    $statesByEntryId[$entry->requireId()] ?? null,
                    $entry,
                    $feed,
                    $labelsByEntryId[$entry->requireId()] ?? [],
                ),
            );
        }
    }

    /** @param list<NamedLabelModel> $labels */
    private static function buildStateLine(
        ?EntryState $state,
        Entry $entry,
        BackedUpFeedModel $feed,
        array $labels,
    ): ?EntryStateLine {
        if (null !== $state) {
            return EntryStateLine::fromState($state, $feed->url, $labels);
        }

        return [] === $labels ? null : EntryStateLine::fromLabels($labels, $entry, $feed);
    }

    /**
     * @return \Generator<int, BackupPartModel>
     */
    private function bufferLines(EntryLine $entryLine, ?EntryStateLine $stateLine): \Generator
    {
        $this->buffer->add($entryLine, $stateLine);
        ++$this->totalEntries;
        if (null !== $stateLine) {
            ++$this->totalEntryStates;
        }

        if ($this->buffer->isFull()) {
            yield $this->buffer->drainPart();
        }
    }

    /**
     * @param list<Entry> $batch
     */
    private function pickLastId(array $batch, int $fallback): int
    {
        return array_last($batch)?->requireId() ?? $fallback;
    }
}
