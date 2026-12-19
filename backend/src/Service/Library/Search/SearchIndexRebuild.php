<?php

declare(strict_types=1);

namespace App\Service\Library\Search;

use App\Repository\EntryRepository;
use App\Repository\SavedSearchRepository;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Index\SearchIndexWriter\SearchIndexWriterInterface;
use App\Service\Library\Search\Model\SearchIndexRebuildModel;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Rebuilds the search index from the database: the repair for writes EntryIndexer swallowed during an outage, and the
 * first fill after setting MEILISEARCH_URL or upgrading Meilisearch. app:search:reindex runs it, or queues it for the
 * worker.
 */
final readonly class SearchIndexRebuild
{
    /** A batch carries each episode's full transcript text, so it stays small enough for one engine request. */
    private const int BATCH_SIZE = 100;

    public function __construct(
        private SearchIndexWriterInterface $writer,
        private EntryRepository $entries,
        private EntityManagerInterface $entityManager,
        private SavedSearchRepository $savedSearches,
        private EntryIndexer $indexer,
        private int $batchSize = self::BATCH_SIZE,
    ) {
    }

    /**
     * @param ?\Closure(int): void $onBatchIndexed called with the running count after every batch
     *
     * @throws SearchEngineUnavailableException
     */
    public function rebuild(?\Closure $onBatchIndexed = null): SearchIndexRebuildModel
    {
        // The clear removes the documents of entries that are gone, which an upsert alone would keep.
        $this->writer->configure();
        $this->writer->clear();

        $indexedCount = $this->indexEveryBatch($onBatchIndexed);

        // Meilisearch runs a compaction ahead of the document tasks queued before it, so it waits for them to settle.
        $this->writer->awaitQueuedWrites();
        $this->writer->compact();

        return new SearchIndexRebuildModel($indexedCount, $this->savedSearches->resetAllMarks());
    }

    /**
     * @param ?\Closure(int): void $onBatchIndexed
     *
     * @throws SearchEngineUnavailableException
     */
    private function indexEveryBatch(?\Closure $onBatchIndexed): int
    {
        $indexed = 0;
        $lastId = 0;

        while (true) {
            $batch = $this->entries->entriesAfterId($lastId, $this->batchSize);
            if ($batch === []) {
                return $indexed;
            }

            $documents = $this->indexer->toIndexedEntries($batch);
            $this->writer->upsert($documents);

            $indexed += \count($documents);
            $lastId = array_last($batch)->requireId();
            $onBatchIndexed?->__invoke($indexed);

            // Bounds memory over a full table: every batch's entities would otherwise stay in the identity map.
            $this->entityManager->clear();
        }
    }
}
