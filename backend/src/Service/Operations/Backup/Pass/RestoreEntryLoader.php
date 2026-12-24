<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Pass;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\LinkCardContent;
use App\Entity\User;
use App\Repository\EntryBatchInserter;
use App\Service\Content\LinkCard\SharedLinkWriter;
use App\Service\Ingestion\Ingest\EntryCategoryWriter;
use App\Service\Library\Label\EntryLabeling;
use App\Service\Library\Label\Model\NamedLabelModel;
use App\Service\Operations\Backup\Dto\BackupLine\EntryLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryShareLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Exception\BackupLoadFailedException;
use App\Service\Operations\Backup\Factory\RestoredEntryStateFactory;
use App\Service\Operations\Backup\RestoreEntries\RestoreEntriesInterface;
use App\Service\Operations\Backup\RestoreEntryShares\RestoreEntrySharesInterface;
use App\Service\Operations\Backup\RestoreEntryStates\RestoreEntryStatesInterface;
use App\Service\Operations\Backup\Support\PrivateFeedRefusal;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Loads one entry part's entries, entry states with their labels, and shares. Constructed per request,
 * never shared: every field is per-run working state, and the User is a
 * reference re-acquired after every clear().
 */
final class RestoreEntryLoader
{
    private const int BATCH = 500;

    private readonly RestoreFeedTargets $targets;

    private User $user;

    private string $bufferedFeedUrl = '';

    /** @var list<EntryLine> */
    private array $bufferedLines = [];

    /** @var list<array{EntryStateLine, int}> states resolved to an entry id, not yet persisted */
    private array $heldStates = [];

    /** @var array<int, \DateTimeImmutable> shares resolved to an entry id, not yet written */
    private array $heldShares = [];

    /** @var array<int, true> ids this restore created, as a set */
    private array $createdEntryIds = [];

    private int $entriesCreated = 0;

    private int $entryStatesCreated = 0;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RestoreEntriesInterface $entries,
        private readonly RestoreEntryStatesInterface $entryStates,
        private readonly RestoreEntrySharesInterface $entryShares,
        private readonly EntryBatchInserter $inserter,
        private readonly SharedLinkWriter $linkWriter,
        private readonly EntryLabeling $labeling,
        private readonly RestoredEntryStateFactory $stateFactory,
        private readonly EntryCategoryWriter $categoryWriter,
        RestoreDestination $destination,
    ) {
        $this->targets = $destination->feeds;
        $this->user = $destination->user;
    }

    public function bufferEntry(EntryLine $line): void
    {
        PrivateFeedRefusal::throwIfPrivateUrl($line->feedUrl);
        if ($line->feedUrl !== $this->bufferedFeedUrl) {
            $this->closeBufferedFeed();
            $this->bufferedFeedUrl = $line->feedUrl;
        }

        $this->bufferedLines[] = $line;
        if (\count($this->bufferedLines) >= self::BATCH) {
            $this->insertBufferedEntries();
        }
    }

    public function loadState(EntryStateLine $line): void
    {
        PrivateFeedRefusal::throwIfPrivateUrl($line->feedUrl);
        // Every entry the file carries is written before the first state is
        // read, so the hash maps below are final by now.
        $this->closeBufferedFeed();

        $entryId = $this->target($line->feedUrl)->entryId($line->guidHash);
        if (null === $entryId) {
            // The entry was withheld — a shared feed the restore may not add
            // to. Its state has nothing to attach to and is dropped with it.
            return;
        }

        $this->heldStates[] = [$line, $entryId];
        if (\count($this->heldStates) >= self::BATCH) {
            $this->writeHeldStates();
        }
    }

    public function loadShare(EntryShareLine $line): void
    {
        PrivateFeedRefusal::throwIfPrivateUrl($line->feedUrl);
        $this->closeBufferedFeed();

        $entryId = $this->target($line->feedUrl)->entryId($line->guidHash);
        if (null === $entryId) {
            return;
        }

        $this->heldShares[$entryId] = $line->sharedAt;
        if (\count($this->heldShares) >= self::BATCH) {
            $this->writeHeldShares();
        }
    }

    public function finish(): void
    {
        $this->closeBufferedFeed();
        $this->writeHeldStates();
        $this->writeHeldShares();
    }

    /** @return list<int> */
    public function createdEntryIds(): array
    {
        return array_keys($this->createdEntryIds);
    }

    public function entriesCreated(): int
    {
        return $this->entriesCreated;
    }

    public function entryStatesCreated(): int
    {
        return $this->entryStatesCreated;
    }

    private function buildState(EntryStateLine $line, int $entryId): EntryState
    {
        $entry = $this->entityManager->getReference(Entry::class, $entryId)
            ?? throw new \LogicException('An entry this restore just wrote has no reference.');

        return $this->stateFactory->create($this->user, $entry, $line);
    }

    private function target(string $feedUrl): RestoreFeedTarget
    {
        return $this->targets->for($feedUrl);
    }

    private function closeBufferedFeed(): void
    {
        if ('' === $this->bufferedFeedUrl) {
            return;
        }

        $this->insertBufferedEntries();
        $this->bufferedFeedUrl = '';
    }

    private function insertBufferedEntries(): void
    {
        $lines = $this->bufferedLines;
        $this->bufferedLines = [];
        if ([] === $lines) {
            return;
        }

        $target = $this->target($this->bufferedFeedUrl);
        if (!$target->acceptsNewEntries) {
            return;
        }

        $fresh = $this->filterUnknownLines($lines, $target);
        if ([] === $fresh) {
            return;
        }

        try {
            $linkIdsByUrl = $this->linkWriter->ensureLinkIds(self::collectCards($fresh));
            $this->inserter->insert($target->feedId, $fresh, $linkIdsByUrl);
            $createdIds = $this->recordCreatedIds($target, $fresh);
            $this->inserter->insertLinkCards($createdIds, $fresh, $linkIdsByUrl);
            $this->inserter->keyArticles(array_values($createdIds));
            $this->inserter->insertOrigins($createdIds, $fresh, $this->bufferedFeedUrl);
            $this->attachCategories($createdIds, $fresh);
        } catch (DbalException $exception) {
            throw BackupLoadFailedException::duringEntries($exception);
        }

        $this->entriesCreated += \count($fresh);
    }

    /**
     * @param array<string, int> $createdIds
     * @param list<EntryLine> $fresh
     */
    private function attachCategories(array $createdIds, array $fresh): void
    {
        $pairs = [];
        foreach ($fresh as $line) {
            if ([] === $line->categories) {
                continue;
            }
            $entry = $this->entityManager->getReference(Entry::class, $createdIds[$line->guidHash])
                ?? throw new \LogicException('An entry this restore just wrote has no reference.');
            $pairs[] = [$entry, $line->categories];
        }
        if ([] === $pairs) {
            return;
        }

        $this->categoryWriter->attachCategories($pairs);
        $this->flushAndClear();
    }

    /**
     * @param list<EntryLine> $lines
     *
     * @return list<LinkCardContent> every root card and quoted card of the lines
     */
    private static function collectCards(array $lines): array
    {
        return array_merge(...array_map(
            static fn (EntryLine $line): array => [
                ...$line->linkCards,
                ...($line->quote?->linkCard === null ? [] : [$line->quote->linkCard]),
            ],
            $lines,
        ));
    }

    /**
     * EntryBatchInserter's contract puts de-duplication on its caller, so this
     * drops both the hashes the feed already holds and any the file repeats.
     *
     * @param list<EntryLine> $lines
     *
     * @return list<EntryLine>
     */
    private function filterUnknownLines(array $lines, RestoreFeedTarget $target): array
    {
        $freshByHash = [];
        foreach ($lines as $line) {
            if (!$target->knowsEntry($line->guidHash)) {
                $freshByHash[$line->guidHash] = $line;
            }
        }

        return array_values($freshByHash);
    }

    /**
     * The multi-row INSERT yields no per-row lastInsertId, so the ids are read
     * back by the hashes just written — at most one batch of them.
     *
     * @param non-empty-list<EntryLine> $inserted
     *
     * @return array<string, int>
     */
    private function recordCreatedIds(RestoreFeedTarget $target, array $inserted): array
    {
        $idsByHash = $this->entries->entryIdsByGuidHash($target->feedId, array_column($inserted, 'guidHash'));
        if (\count($idsByHash) !== \count($inserted)) {
            throw new \LogicException('An entry this restore just wrote cannot be read back.');
        }

        $target->learn($idsByHash);
        foreach ($idsByHash as $entryId) {
            $this->createdEntryIds[$entryId] = true;
        }

        return $idsByHash;
    }

    /**
     * An existing state row wins over the file: that keeps a retried part
     * idempotent and a click made mid-restore intact.
     */
    private function writeHeldStates(): void
    {
        $held = $this->heldStates;
        $this->heldStates = [];
        if ([] === $held) {
            return;
        }

        $entryIds = array_map(static fn (array $pair): int => $pair[1], $held);
        $userId = $this->user->requireId();
        $alreadyStated = array_flip($this->entryStates->entryIdsWithStateForUser($userId, $entryIds));
        $labelsByEntryId = [];
        foreach ($held as [$line, $entryId]) {
            if (isset($alreadyStated[$entryId])) {
                continue;
            }

            $state = $this->buildState($line, $entryId);
            $this->entityManager->persist($state);
            ++$this->entryStatesCreated;
            if ([] !== $line->labels) {
                $labelsByEntryId[$entryId] = self::buildNamedLabels($line->labels, $state);
            }
        }

        $this->flushAndClear();
        $this->attachLabels($labelsByEntryId);
    }

    /**
     * @param list<string> $names
     *
     * @return list<NamedLabelModel>
     */
    private static function buildNamedLabels(array $names, EntryState $state): array
    {
        $labeledAt = $state->marks()->findLastSavedAt() ?? $state->getEntry()->getEffectiveDate();

        return array_map(static fn (string $name): NamedLabelModel => new NamedLabelModel($name, $labeledAt), $names);
    }

    /** @param array<int, list<NamedLabelModel>> $labelsByEntryId */
    private function attachLabels(array $labelsByEntryId): void
    {
        if ([] === $labelsByEntryId) {
            return;
        }

        try {
            $this->labeling->attachByName($this->user, $labelsByEntryId);
        } catch (DbalException $exception) {
            throw BackupLoadFailedException::duringEntries($exception);
        }
    }

    private function writeHeldShares(): void
    {
        $held = $this->heldShares;
        $this->heldShares = [];
        if ([] === $held) {
            return;
        }

        try {
            $this->entryShares->addMissingForUser($this->user->requireId(), $held);
        } catch (DbalException $exception) {
            throw BackupLoadFailedException::duringEntries($exception);
        }
    }

    private function flushAndClear(): void
    {
        try {
            $this->entityManager->flush();
        } catch (DbalException $exception) {
            throw BackupLoadFailedException::duringEntries($exception);
        }

        $userId = $this->user->requireId();
        $this->entityManager->clear();
        $this->user = $this->entityManager->getReference(User::class, $userId)
            ?? throw new \LogicException('A user just referenced by id cannot be re-acquired after clear().');
    }
}
