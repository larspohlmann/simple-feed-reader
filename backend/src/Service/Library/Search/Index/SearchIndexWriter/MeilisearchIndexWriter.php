<?php

declare(strict_types=1);

namespace App\Service\Library\Search\Index\SearchIndexWriter;

use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Exception\SearchIndexQueueStuckException;
use App\Service\Library\Search\Index\MeilisearchRequests;
use App\Service\Library\Search\Index\Model\IndexedEntryModel;
use App\Service\Library\Search\SearchEngineCapability;
use Symfony\Component\Clock\ClockInterface;

/**
 * The write side of Meilisearch's wire format (docs/meilisearch-wire-format.md). Writes are enqueued (202) and never
 * polled: an ingest-time write must not wait on the task queue, and app:search:reindex repairs a lost one. Only the
 * rebuild awaits the queue.
 */
final readonly class MeilisearchIndexWriter implements SearchIndexWriterInterface
{
    private const int QUEUE_POLL_SECONDS = 5;

    /** Far above a measured full rebuild (172k entries in 4.5 min, #3080); a queue still busy after this is stuck. */
    private const int QUEUE_WAIT_LIMIT_SECONDS = 7200;

    /**
     * Built from the probes in docs/meilisearch-wire-format.md. `sort` leads `rankingRules` because the keyset cursor
     * pages by (effectiveDate, id): a relevance rule ahead of it pulls an old match onto page one, and the cursor then
     * skips every newer one.
     *
     * @var array{
     *     searchableAttributes: list<string>,
     *     filterableAttributes: list<string>,
     *     sortableAttributes: list<string>,
     *     rankingRules: list<string>,
     * }
     */
    private const array SETTINGS = [
        'searchableAttributes' => ['title', 'summary', 'content', 'transcript', 'feedTitle'],
        'filterableAttributes' => ['feedId', 'effectiveDate', 'id'],
        'sortableAttributes' => ['effectiveDate', 'id'],
        'rankingRules' => ['sort', 'words', 'typo', 'proximity', 'attribute', 'exactness'],
    ];

    public function __construct(
        private MeilisearchRequests $requests,
        private SearchEngineCapability $capability,
        private ClockInterface $clock,
    ) {
    }

    public function configure(): void
    {
        $this->write('PATCH', $this->indexPath('/settings'), [
            'json' => self::SETTINGS,
        ]);
    }

    public function upsert(array $entries): void
    {
        if ([] === $entries) {
            return;
        }

        // `id` and `feedId` both end in "id", so Meilisearch cannot infer the key (docs/meilisearch-wire-format.md).
        $this->write('POST', $this->indexPath('/documents?primaryKey=id'), [
            'json' => array_map($this->buildDocument(...), $entries),
        ]);
    }

    public function forget(array $entryIds): void
    {
        if ([] === $entryIds) {
            return;
        }

        $this->write('POST', $this->indexPath('/documents/delete-batch'), [
            'json' => $entryIds,
        ]);
    }

    public function clear(): void
    {
        $this->write('DELETE', $this->indexPath('/documents'));
    }

    public function compact(): void
    {
        $this->write('POST', $this->indexPath('/compact'));
    }

    public function awaitQueuedWrites(): void
    {
        $this->whenConfigured($this->awaitEmptyQueue(...));
    }

    /**
     * @throws SearchEngineUnavailableException
     */
    private function awaitEmptyQueue(): void
    {
        $deadline = $this->clock->now()->modify(sprintf('+%d seconds', self::QUEUE_WAIT_LIMIT_SECONDS));
        while ($this->countQueuedWrites() > 0) {
            if ($this->clock->now() >= $deadline) {
                throw new SearchIndexQueueStuckException(sprintf(
                    'The search engine still had writes queued after %d seconds.',
                    self::QUEUE_WAIT_LIMIT_SECONDS,
                ));
            }
            $this->clock->sleep(self::QUEUE_POLL_SECONDS);
        }
    }

    /**
     * @throws SearchEngineUnavailableException
     */
    private function countQueuedWrites(): int
    {
        $body = $this->requests->fetchBody(
            'GET',
            '/tasks?indexUids=' . MeilisearchRequests::INDEX . '&statuses=enqueued,processing&limit=1',
        );
        $decoded = json_decode($body, true);
        if (!\is_array($decoded) || !isset($decoded['total']) || !\is_int($decoded['total'])) {
            throw new SearchEngineUnavailableException('The search engine answered with an unreadable task list.');
        }

        return $decoded['total'];
    }

    /**
     * @return array{
     *     id: int,
     *     feedId: int,
     *     title: string,
     *     summary: ?string,
     *     content: ?string,
     *     transcript: ?string,
     *     feedTitle: ?string,
     *     effectiveDate: int,
     * }
     */
    private function buildDocument(IndexedEntryModel $entry): array
    {
        return [
            'id' => $entry->id,
            'feedId' => $entry->feedId,
            'title' => $entry->title,
            'summary' => $entry->summary,
            'content' => $entry->content,
            'transcript' => $entry->transcript,
            'feedTitle' => $entry->feedTitle,
            'effectiveDate' => $entry->effectiveDate->getTimestamp(),
        ];
    }

    private function indexPath(string $suffix): string
    {
        return '/indexes/' . MeilisearchRequests::INDEX . $suffix;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws SearchEngineUnavailableException
     */
    private function write(string $method, string $path, array $options = []): void
    {
        $this->whenConfigured(fn () => $this->requests->fetchBody($method, $path, $options));
    }

    /**
     * An empty MEILISEARCH_URL makes every write a no-op, not a relative-URL error on every maintenance tick. find()
     * needs no guard: EntrySearchWithFallback never reads from an unconfigured engine.
     *
     * @param \Closure(): mixed $action
     *
     * @throws SearchEngineUnavailableException
     */
    private function whenConfigured(\Closure $action): void
    {
        if ($this->capability->isConfigured()) {
            $action();
        }
    }
}
