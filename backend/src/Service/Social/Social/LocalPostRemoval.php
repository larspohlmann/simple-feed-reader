<?php

declare(strict_types=1);

namespace App\Service\Social\Social;

use App\Entity\Entry;
use App\Entity\EntryGuid;
use App\Repository\PostRemovalRepository;
use App\Repository\StoredPostCopy;
use App\Repository\ThreadChainRepository;
use App\Service\Library\Search\EntryIndexer;

/** Removes a post its network no longer has: every stored copy, each kept with its replies from being stored again. */
final readonly class LocalPostRemoval
{
    public function __construct(
        private PostRemovalRepository $removals,
        private ThreadChainRepository $threadChains,
        private DeletedPostTombstones $tombstones,
        private EntryIndexer $indexer,
        private SocialCountsCache $countsCache,
    ) {
    }

    public function removeWithoutReplies(Entry $entry): void
    {
        $this->remove($entry, []);
    }

    /** @param list<string> $replyGuids the guids the post's deleted thread replies may come back under */
    public function remove(Entry $entry, array $replyGuids): void
    {
        $copies = $this->removals->findCopies($entry);
        $this->removeCopies($entry, $copies, array_map(EntryGuid::hashGuid(...), $replyGuids));
    }

    /** Removes the entry alone: every other stored copy of its post stays. */
    public function removeOnlyThisCopy(Entry $entry): void
    {
        $copy = new StoredPostCopy($entry->requireId(), $entry->getFeed()->requireId(), $entry->getGuidHash());
        $this->removeCopies($entry, [$copy], []);
    }

    /**
     * @param list<StoredPostCopy> $copies
     * @param list<string>         $replyHashes
     */
    private function removeCopies(Entry $entry, array $copies, array $replyHashes): void
    {
        $entryIds = array_map(static fn (StoredPostCopy $copy): int => $copy->entryId, $copies);
        $descendantLevels = $this->threadChains->findDescendantLevelsDeepestFirst($entryIds);
        foreach ($this->guidHashesByFeed($copies, array_merge(...$descendantLevels)) as $feedId => $guidHashes) {
            $this->tombstones->bury($feedId, [...$guidHashes, ...$replyHashes]);
        }
        $this->countsCache->forget($entry);
        $this->indexer->forget($this->removals->deleteEntries($entryIds, $descendantLevels));
    }

    /**
     * @param list<StoredPostCopy> $copies
     * @param list<int>            $descendantIds
     *
     * @return array<int, list<string>> by feed id
     */
    private function guidHashesByFeed(array $copies, array $descendantIds): array
    {
        $byFeed = [];
        foreach ($copies as $copy) {
            $byFeed[$copy->feedId][] = $copy->guidHash;
        }
        foreach ($this->threadChains->findGuidsByFeed($descendantIds) as $feedId => $guids) {
            $byFeed[$feedId] = [...$byFeed[$feedId] ?? [], ...array_map(EntryGuid::hashGuid(...), $guids)];
        }

        return $byFeed;
    }
}
