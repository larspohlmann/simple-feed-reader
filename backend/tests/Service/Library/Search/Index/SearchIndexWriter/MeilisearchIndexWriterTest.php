<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Search\Index\SearchIndexWriter;

use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Exception\SearchIndexQueueStuckException;
use App\Service\Library\Search\Index\MeilisearchRequests;
use App\Service\Library\Search\Index\Model\IndexedEntryModel;
use App\Service\Library\Search\Index\SearchIndexWriter\MeilisearchIndexWriter;
use App\Service\Library\Search\SearchEngineCapability;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MeilisearchIndexWriterTest extends TestCase
{
    private const string BASE_URL = 'http://meilisearch.test:7700';
    private const string API_KEY = 'test-master-key';

    /** @var array{method: string, url: string, body: ?string, headers: list<string>} */
    private array $capturedRequest = ['method' => '', 'url' => '', 'body' => null, 'headers' => []];

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-19 12:00:00');
    }

    private function index(MockHttpClient $client): MeilisearchIndexWriter
    {
        $capability = new SearchEngineCapability(self::BASE_URL, self::API_KEY);

        return new MeilisearchIndexWriter(new MeilisearchRequests($client, $capability), $capability, $this->clock);
    }

    private function unconfiguredIndex(MockHttpClient $client): MeilisearchIndexWriter
    {
        $capability = new SearchEngineCapability('', '');

        return new MeilisearchIndexWriter(new MeilisearchRequests($client, $capability), $capability, $this->clock);
    }

    private function clientThatMustNotBeCalled(): MockHttpClient
    {
        return new MockHttpClient(static function (): MockResponse {
            self::fail('An unconfigured search engine must not perform an HTTP call.');
        });
    }

    /** Answers every request with $response and captures it; each test makes exactly one call. */
    private function clientCapturing(MockResponse $response): MockHttpClient
    {
        return new MockHttpClient(
            function (string $method, string $url, array $options) use ($response): MockResponse {
                $body = $options['body'] ?? null;
                $headers = $options['headers'] ?? [];
                $this->capturedRequest = [
                    'method' => $method,
                    'url' => $url,
                    'body' => \is_string($body) ? $body : null,
                    'headers' => \is_array($headers) ? array_values(array_filter($headers, 'is_string')) : [],
                ];

                return $response;
            },
        );
    }

    /** @return array<string, mixed> the captured request's body, decoded as a JSON object */
    private function capturedJsonObject(): array
    {
        $decoded = json_decode((string) $this->capturedRequest['body'], true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** @return list<mixed> the captured request's body, decoded as a JSON array */
    private function capturedJsonList(): array
    {
        $decoded = json_decode((string) $this->capturedRequest['body'], true);
        self::assertIsArray($decoded);

        /** @var list<mixed> $decoded */
        return $decoded;
    }

    public function testConfigureSendsTheSettingsToThePatchEndpoint(): void
    {
        $response = new MockResponse('{"taskUid":0,"status":"enqueued"}', ['http_code' => 202]);
        $this->index($this->clientCapturing($response))->configure();

        self::assertSame('PATCH', $this->capturedRequest['method']);
        self::assertSame(self::BASE_URL . '/indexes/entries/settings', $this->capturedRequest['url']);

        $decoded = $this->capturedJsonObject();
        self::assertSame(['title', 'summary', 'content', 'transcript', 'feedTitle'], $decoded['searchableAttributes']);
        self::assertSame(['feedId', 'effectiveDate', 'id'], $decoded['filterableAttributes']);
        self::assertSame(['effectiveDate', 'id'], $decoded['sortableAttributes']);
        self::assertSame(
            ['sort', 'words', 'typo', 'proximity', 'attribute', 'exactness'],
            $decoded['rankingRules'],
        );
    }

    public function testUpsertPostsTheDocumentsWithEffectiveDateAsAUnixTimestamp(): void
    {
        $response = new MockResponse('{"taskUid":1,"status":"enqueued"}', ['http_code' => 202]);
        $client = $this->clientCapturing($response);

        $entry = new IndexedEntryModel(
            42,
            7,
            'How to receive a package',
            'A short summary',
            'The plain-text body',
            'Ann: Hallo',
            'Example Feed',
            new \DateTimeImmutable('@1700000000'),
        );
        $this->index($client)->upsert([$entry]);

        self::assertSame('POST', $this->capturedRequest['method']);
        // primaryKey=id is mandatory: a document carrying both `id` and `feedId`
        // defeats Meilisearch's primary-key inference (docs/meilisearch-wire-format.md).
        self::assertSame(
            self::BASE_URL . '/indexes/entries/documents?primaryKey=id',
            $this->capturedRequest['url'],
        );

        self::assertSame([[
            'id' => 42,
            'feedId' => 7,
            'title' => 'How to receive a package',
            'summary' => 'A short summary',
            'content' => 'The plain-text body',
            'transcript' => 'Ann: Hallo',
            'feedTitle' => 'Example Feed',
            'effectiveDate' => 1700000000,
        ]], $this->capturedJsonList());
    }

    public function testUpsertCarriesNullableFieldsAsNull(): void
    {
        $response = new MockResponse('{"taskUid":1,"status":"enqueued"}', ['http_code' => 202]);
        $client = $this->clientCapturing($response);

        $entry = new IndexedEntryModel(1, 1, 'Title only', null, null, null, null, new \DateTimeImmutable('@0'));
        $this->index($client)->upsert([$entry]);

        $document = $this->capturedJsonList()[0];
        self::assertIsArray($document);
        self::assertNull($document['summary']);
        self::assertNull($document['content']);
        self::assertNull($document['transcript']);
        self::assertNull($document['feedTitle']);
    }

    public function testAnEmptyUpsertPerformsNoHttpCall(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            self::fail('upsert([]) must not perform an HTTP call.');
        });

        $this->index($client)->upsert([]);

        self::assertSame(0, $client->getRequestsCount());
    }

    public function testForgetPostsTheIdListToTheDeleteBatchEndpoint(): void
    {
        $response = new MockResponse('{"taskUid":2,"status":"enqueued"}', ['http_code' => 202]);
        $this->index($this->clientCapturing($response))->forget([11, 12, 13]);

        self::assertSame('POST', $this->capturedRequest['method']);
        self::assertSame(
            self::BASE_URL . '/indexes/entries/documents/delete-batch',
            $this->capturedRequest['url'],
        );
        self::assertSame([11, 12, 13], $this->capturedJsonList());
    }

    public function testAnEmptyForgetPerformsNoHttpCall(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            self::fail('forget([]) must not perform an HTTP call.');
        });

        $this->index($client)->forget([]);

        self::assertSame(0, $client->getRequestsCount());
    }

    public function testClearDeletesEveryDocumentButLeavesTheIndexInPlace(): void
    {
        $response = new MockResponse('{"taskUid":3,"status":"enqueued"}', ['http_code' => 202]);
        $this->index($this->clientCapturing($response))->clear();

        self::assertSame('DELETE', $this->capturedRequest['method']);
        self::assertSame(self::BASE_URL . '/indexes/entries/documents', $this->capturedRequest['url']);
    }

    public function testCompactPostsToTheIndexCompactEndpoint(): void
    {
        $response = new MockResponse('{"taskUid":4,"status":"enqueued"}', ['http_code' => 202]);
        $this->index($this->clientCapturing($response))->compact();

        self::assertSame('POST', $this->capturedRequest['method']);
        self::assertSame(self::BASE_URL . '/indexes/entries/compact', $this->capturedRequest['url']);
    }

    public function testAwaitQueuedWritesPollsUntilNoTaskIsLeft(): void
    {
        $answers = ['{"total":2}', '{"total":0}'];
        $requests = [];
        $client = new MockHttpClient(
            static function (string $method, string $url) use (&$answers, &$requests): MockResponse {
                $requests[] = $method . ' ' . $url;

                return new MockResponse((string) array_shift($answers));
            },
        );
        $startedAt = $this->clock->now();

        $this->index($client)->awaitQueuedWrites();

        $pendingTasks = 'GET ' . self::BASE_URL . '/tasks?indexUids=entries&statuses=enqueued,processing&limit=1';
        self::assertSame([$pendingTasks, $pendingTasks], $requests);
        self::assertSame(5, $this->clock->now()->getTimestamp() - $startedAt->getTimestamp());
    }

    public function testAwaitQueuedWritesGivesUpAfterTwoHours(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('{"total":1}'));
        $startedAt = $this->clock->now();

        try {
            $this->index($client)->awaitQueuedWrites();
            self::fail('A queue that never drains must not be awaited forever.');
        } catch (SearchIndexQueueStuckException) {
            self::assertSame(7200, $this->clock->now()->getTimestamp() - $startedAt->getTimestamp());
        }
    }

    public function testAwaitQueuedWritesRejectsAnUnreadableAnswer(): void
    {
        $client = new MockHttpClient(new MockResponse('{"results":[]}'));

        $this->expectException(SearchEngineUnavailableException::class);
        $this->index($client)->awaitQueuedWrites();
    }

    public function testAwaitQueuedWritesIsANoOpWithoutAConfiguredEngine(): void
    {
        $client = $this->clientThatMustNotBeCalled();

        $this->unconfiguredIndex($client)->awaitQueuedWrites();

        self::assertSame(0, $client->getRequestsCount());
    }

    public function testCompactIsANoOpWithoutAConfiguredEngine(): void
    {
        $client = $this->clientThatMustNotBeCalled();

        $this->unconfiguredIndex($client)->compact();

        self::assertSame(0, $client->getRequestsCount());
    }

    /**
     * An empty MEILISEARCH_URL is a supported setup: every write must do nothing, not fail on a relative URL on each
     * maintenance tick.
     */
    public function testConfigureIsANoOpWhenNoEngineIsConfigured(): void
    {
        $client = $this->clientThatMustNotBeCalled();

        $this->unconfiguredIndex($client)->configure();

        self::assertSame(0, $client->getRequestsCount());
    }

    public function testUpsertIsANoOpWhenNoEngineIsConfigured(): void
    {
        $client = $this->clientThatMustNotBeCalled();

        $this->unconfiguredIndex($client)->upsert([new IndexedEntryModel(
            42,
            7,
            'How to receive a package',
            'A short summary',
            'The plain-text body',
            null,
            'Example Feed',
            new \DateTimeImmutable('@1700000000'),
        )]);

        self::assertSame(0, $client->getRequestsCount());
    }

    public function testForgetIsANoOpWhenNoEngineIsConfigured(): void
    {
        $client = $this->clientThatMustNotBeCalled();

        $this->unconfiguredIndex($client)->forget([11, 12, 13]);

        self::assertSame(0, $client->getRequestsCount());
    }

    public function testClearIsANoOpWhenNoEngineIsConfigured(): void
    {
        $client = $this->clientThatMustNotBeCalled();

        $this->unconfiguredIndex($client)->clear();

        self::assertSame(0, $client->getRequestsCount());
    }

    public function testAWriteTransportFailureBecomesSearchEngineUnavailable(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            throw new TransportException('Connection refused');
        });

        $this->expectException(SearchEngineUnavailableException::class);
        $this->index($client)->configure();
    }

    public function testAWriteServerErrorBecomesSearchEngineUnavailable(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 503]));

        $this->expectException(SearchEngineUnavailableException::class);
        $this->index($client)->clear();
    }
}
