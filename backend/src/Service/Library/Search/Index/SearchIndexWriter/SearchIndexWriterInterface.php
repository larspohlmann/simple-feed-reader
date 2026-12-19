<?php

declare(strict_types=1);

namespace App\Service\Library\Search\Index\SearchIndexWriter;

use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Index\Model\IndexedEntryModel;

/**
 * The write side of the index gateway. See SearchIndexReaderInterface for why this is
 * a second interface rather than one wider one.
 */
interface SearchIndexWriterInterface
{
    /**
     * Applies the index's searchable/filterable/sortable attributes; creates
     * the index on first call.
     *
     * @throws SearchEngineUnavailableException
     */
    public function configure(): void;

    /**
     * @param list<IndexedEntryModel> $entries
     *
     * @throws SearchEngineUnavailableException
     */
    public function upsert(array $entries): void;

    /**
     * @param list<int> $entryIds
     *
     * @throws SearchEngineUnavailableException
     */
    public function forget(array $entryIds): void;

    /**
     * Removes every document; the index and its settings survive.
     *
     * @throws SearchEngineUnavailableException
     */
    public function clear(): void;

    /**
     * Returns once the engine has no write left enqueued or processing for the index.
     *
     * @throws SearchEngineUnavailableException
     */
    public function awaitQueuedWrites(): void;

    /**
     * Rewrites the index's storage without the space deletions left behind.
     *
     * @throws SearchEngineUnavailableException
     */
    public function compact(): void;
}
