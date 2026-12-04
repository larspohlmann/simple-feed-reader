<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Refresh;

use App\Entity\Entry;
use App\Entity\EntryGuid;
use App\Entity\Feed;
use App\Service\Ingestion\Feed\FeedScheduler;
use App\Service\Ingestion\Ingest\ArrivedEntries;
use App\Service\Ingestion\Ingest\EntryIngestor;
use App\Service\Ingestion\Ingest\Pass\FeedIngestContext;
use App\Service\Ingestion\Ingest\StoredEntryRefresher;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Ingestion\Refresh\Model\FeedRefreshResultModel;
use App\Service\Ingestion\Refresh\Model\IncomingFeedModel;
use App\Service\Ingestion\Refresh\Model\StoredPageModel;
use App\Service\Library\Search\EntryIndexer;
use App\Service\Social\Completion\ShareEnrichmentQueue;
use App\Service\Social\Social\DeletedPostTombstones;
use App\Service\Social\Social\Model\TimelinePageModel;
use App\Service\Social\Thread\ThreadParents;
use Doctrine\ORM\EntityManagerInterface;

/** Stores a page of a feed's entries, whether a fetched body or a social timeline brought it. */
final readonly class IncomingPageStore
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EntryIngestor $ingestor,
        private StoredEntryRefresher $storedEntryRefresher,
        private FeedScheduler $scheduler,
        private FeedShareEnrichment $shareEnrichment,
        private ShareEnrichmentQueue $enrichmentQueue,
        private ThreadParents $threadParents,
        private DeletedPostTombstones $tombstones,
        private ArrivedEntries $arrived,
        private EntryIndexer $entryIndexer,
    ) {
    }

    /** @throws \DateMalformedStringException */
    public function storeTimeline(
        Feed $feed,
        TimelinePageModel $page,
        FeedIngestContext $context,
    ): FeedRefreshResultModel {
        return $this->store($feed, new IncomingFeedModel($page->parsed, $page->knownShares), $context);
    }

    /** @throws \DateMalformedStringException */
    public function store(Feed $feed, IncomingFeedModel $incoming, FeedIngestContext $context): FeedRefreshResultModel
    {
        $this->entityManager->beginTransaction();
        try {
            $page = $this->storePage($feed, $this->withoutDeletedPosts($feed, $incoming), $context);
            $this->entityManager->commit();
        } catch (\Throwable $exception) {
            $this->entityManager->rollback();

            throw $exception;
        }
        $this->arrived->settle($page->createdRoots);
        $this->entryIndexer->forget($page->linkedIds());
        $this->shareEnrichment->enrich($feed);

        return FeedRefreshResultModel::fetched(\count($page->createdRoots));
    }

    /**
     * A reply is linked before the shares are queued, so a continuation and a root its page threaded await no thread.
     *
     * @throws \DateMalformedStringException
     */
    private function storePage(Feed $feed, IncomingFeedModel $stored, FeedIngestContext $context): StoredPageModel
    {
        // A backfilled image is not new content, so it stays out of the count.
        $this->storedEntryRefresher->refreshStoredEntries($feed, $stored->parsed);
        $createdEntries = $this->ingestor->ingest($feed, $stored->parsed, $context);
        $this->entityManager->flush();
        $linked = $this->threadParents->linkPage($feed, $stored->parsed->entries);
        $createdRoots = self::collectRoots($createdEntries);
        $this->scheduler->recordSuccess($feed, \count($createdRoots));
        $this->enrichmentQueue->queueWithKnownShares(
            $createdEntries,
            $stored->knownShares->withoutRepliesFor(self::collectParentGuids($linked)),
        );
        $this->threadParents->raiseRootShareKinds($linked);
        $this->entityManager->flush();

        return new StoredPageModel($createdRoots, $linked);
    }

    private function withoutDeletedPosts(Feed $feed, IncomingFeedModel $incoming): IncomingFeedModel
    {
        if (null === $feed->getNetwork()) {
            return $incoming;
        }
        $buried = array_flip($this->tombstones->findBuriedHashes($feed->requireId()));

        return $incoming->withParsed($incoming->parsed->withEntries(array_values(array_filter(
            $incoming->parsed->entries,
            static fn (ParsedEntryModel $entry): bool => !isset($buried[EntryGuid::hashGuid($entry->guid)]),
        ))));
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<Entry>
     */
    private static function collectRoots(array $entries): array
    {
        return array_values(array_filter($entries, static fn (Entry $entry): bool => $entry->getParent() === null));
    }

    /**
     * @param list<Entry> $linked
     *
     * @return list<string>
     */
    private static function collectParentGuids(array $linked): array
    {
        $guids = [];
        foreach ($linked as $entry) {
            $parent = $entry->getParent();
            if ($parent !== null) {
                $guids[] = $parent->getGuid();
            }
        }

        return $guids;
    }
}
