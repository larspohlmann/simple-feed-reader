<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Search\Index\SearchIndexReader;

use App\Enum\ListOrder;
use App\Pagination\EntryCursor;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Index\Model\IndexedEntryModel;
use App\Service\Library\Search\Index\Model\IndexSearchModel;
use App\Service\Library\Search\Index\SearchIndexReader\MeilisearchIndex;
use App\Service\Library\Search\Model\SearchTermsModel;
use App\Service\Library\Search\SearchEngineCapability;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MeilisearchIndexTest extends TestCase
{
    private const string BASE_URL = 'http://meilisearch.test:7700';
    private const string API_KEY = 'test-master-key';

    /** @var array{method: string, url: string, body: ?string, headers: list<string>} */
    private array $capturedRequest = ['method' => '', 'url' => '', 'body' => null, 'headers' => []];

    private function index(MockHttpClient $client): MeilisearchIndex
    {
        return new MeilisearchIndex($client, new SearchEngineCapability(self::BASE_URL, self::API_KEY));
    }

    private function unconfiguredIndex(MockHttpClient $client): MeilisearchIndex
    {
        return new MeilisearchIndex($client, new SearchEngineCapability('', ''));
    }

    private function clientThatMustNotBeCalled(): MockHttpClient
    {
        return new MockHttpClient(static function (): MockResponse {
            self::fail('An unconfigured search engine must not perform an HTTP call.');
        });
    }

    private function search(): IndexSearchModel
    {
        return new IndexSearchModel(SearchTermsModel::fromInput('widgets gizmos'), [1, 2], null, 20);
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

    /** @return list<array<string, mixed>> the captured request's `queries` array, decoded from the body */
    private function capturedQueries(): array
    {
        $queries = $this->capturedJsonObject()['queries'];
        self::assertIsArray($queries);

        /** @var list<array<string, mixed>> $queries */
        return $queries;
    }

    public function testFindSendsMatchingStrategyAllAndTheTermsJoinedBySpace(): void
    {
        $this->index($this->clientCapturing(new MockResponse('{"hits":[]}')))->find($this->search());

        $decoded = $this->capturedJsonObject();
        self::assertSame('all', $decoded['matchingStrategy']);
        self::assertSame('widgets gizmos', $decoded['q']);
    }

    public function testAWholeWordSearchSendsEveryTermAsItsOwnQuotedPhrase(): void
    {
        $client = $this->clientCapturing(new MockResponse('{"hits":[]}'));
        // The trailing space is the whole-word signal (SearchTermsModel::fromInput).
        $this->index($client)->find(
            new IndexSearchModel(SearchTermsModel::fromInput('widgets gizmos '), [1, 2], null, 20),
        );

        // A phrase matches the word exactly; a bare term also matches by prefix
        // and by typo, which is how a search for "punk " answered with
        // "Pünktlichkeit" (#450, probed against Meilisearch v1.13).
        self::assertSame('"widgets" "gizmos"', $this->capturedJsonObject()['q']);
    }

    public function testADoubleQuoteInsideATermBecomesAWordBoundaryRatherThanAPhraseDelimiter(): void
    {
        $client = $this->clientCapturing(new MockResponse('{"hits":[]}'));
        $this->index($client)->find(
            new IndexSearchModel(SearchTermsModel::fromInput('wid"gets '), [1], null, 20),
        );

        // Left as typed it would close the phrase early and leave one hanging
        // open; as a space it reads the way the LIKE engine already reads a
        // quote — as a word boundary.
        self::assertSame('"wid gets"', $this->capturedJsonObject()['q']);
    }

    public function testADoubleQuoteInASubstringSearchIsNeutralizedToo(): void
    {
        $client = $this->clientCapturing(new MockResponse('{"hits":[]}'));
        $this->index($client)->find(
            new IndexSearchModel(SearchTermsModel::fromInput('wid"gets'), [1], null, 20),
        );

        self::assertSame('wid gets', $this->capturedJsonObject()['q']);
    }

    public function testAPhraseSearchSendsTheWholeQueryAsOneQuotedPhrase(): void
    {
        $client = $this->clientCapturing(new MockResponse('{"hits":[]}'));
        // Wrapping the query in double quotes is the phrase signal
        // (SearchTermsModel::fromInput); Meilisearch's own phrase syntax then asks
        // for those words in order and adjacent.
        $this->index($client)->find(
            new IndexSearchModel(SearchTermsModel::fromInput('"widgets gizmos"'), [1, 2], null, 20),
        );

        self::assertSame('"widgets gizmos"', $this->capturedJsonObject()['q']);
    }

    public function testFindSendsTheFeedIdFilter(): void
    {
        $client = $this->clientCapturing(new MockResponse('{"hits":[]}'));
        $this->index($client)->find(new IndexSearchModel(SearchTermsModel::fromInput('widgets'), [3, 7], null, 20));

        self::assertSame('feedId IN [3,7]', $this->capturedJsonObject()['filter']);
    }

    public function testACursorAddsTheCompoundEffectiveDateIdPredicate(): void
    {
        $client = $this->clientCapturing(new MockResponse('{"hits":[]}'));
        $cursor = new EntryCursor(new \DateTimeImmutable('@100'), 5);
        $this->index($client)->find(new IndexSearchModel(SearchTermsModel::fromInput('widgets'), [1, 2], $cursor, 20));

        self::assertSame(
            'feedId IN [1,2] AND (effectiveDate < 100 OR (effectiveDate = 100 AND id < 5))',
            $this->capturedJsonObject()['filter'],
        );
    }

    public function testNoCursorAddsNoCursorPredicate(): void
    {
        $client = $this->clientCapturing(new MockResponse('{"hits":[]}'));
        $this->index($client)->find(new IndexSearchModel(SearchTermsModel::fromInput('widgets'), [1, 2], null, 20));

        $filter = $this->capturedJsonObject()['filter'];
        self::assertSame('feedId IN [1,2]', $filter);
        self::assertStringNotContainsString('effectiveDate', $filter);
    }

    public function testASearchAmongEntriesFiltersByIdAloneAndSendsTheirCountAsTheLimit(): void
    {
        $client = $this->clientCapturing(new MockResponse('{"hits":[]}'));
        $this->index($client)->find(IndexSearchModel::amongEntries(SearchTermsModel::fromInput('widgets'), [5, 9, 12]));

        $query = $this->capturedJsonObject();
        self::assertSame('id IN [5,9,12]', $query['filter']);
        self::assertSame(3, $query['limit']);
    }

    public function testAnEntryIdFilterJoinsTheFeedFilterWithAnd(): void
    {
        $client = $this->clientCapturing(new MockResponse('{"hits":[]}'));
        $search = new IndexSearchModel(SearchTermsModel::fromInput('widgets'), [3], null, 20, [5, 9]);
        $this->index($client)->find($search);

        self::assertSame('feedId IN [3] AND id IN [5,9]', $this->capturedJsonObject()['filter']);
    }

    public function testFindSortsByEffectiveDateThenIdBothDescending(): void
    {
        $this->index($this->clientCapturing(new MockResponse('{"hits":[]}')))->find($this->search());

        self::assertSame(['effectiveDate:desc', 'id:desc'], $this->capturedJsonObject()['sort']);
    }

    public function testAnOldestFirstSearchSortsBothKeysAscending(): void
    {
        $search = new IndexSearchModel(
            SearchTermsModel::fromInput('widgets'),
            [1, 2],
            null,
            20,
            order: ListOrder::OldestFirst,
        );
        $this->index($this->clientCapturing(new MockResponse('{"hits":[]}')))->find($search);

        self::assertSame(['effectiveDate:asc', 'id:asc'], $this->capturedJsonObject()['sort']);
    }

    public function testAnOldestFirstCursorAddsTheMirroredPredicate(): void
    {
        $cursor = new EntryCursor(new \DateTimeImmutable('@100'), 5);
        $search = new IndexSearchModel(
            SearchTermsModel::fromInput('widgets'),
            [1, 2],
            $cursor,
            20,
            order: ListOrder::OldestFirst,
        );
        $this->index($this->clientCapturing(new MockResponse('{"hits":[]}')))->find($search);

        self::assertSame(
            'feedId IN [1,2] AND (effectiveDate > 100 OR (effectiveDate = 100 AND id > 5))',
            $this->capturedJsonObject()['filter'],
        );
    }

    public function testFindRetrievesOnlyIdAndHighlightsTitleAndSummary(): void
    {
        $this->index($this->clientCapturing(new MockResponse('{"hits":[]}')))->find($this->search());

        $decoded = $this->capturedJsonObject();
        self::assertSame(['id'], $decoded['attributesToRetrieve']);
        self::assertSame(['title', 'summary'], $decoded['attributesToHighlight']);
        // Sentinel tags, not <mark>: see MeilisearchIndex::HIGHLIGHT_START.
        self::assertSame('[[sfr:hl]]', $decoded['highlightPreTag']);
        self::assertSame('[[/sfr:hl]]', $decoded['highlightPostTag']);
    }

    public function testFindSendsTheLimit(): void
    {
        $client = $this->clientCapturing(new MockResponse('{"hits":[]}'));
        $this->index($client)->find(new IndexSearchModel(SearchTermsModel::fromInput('widgets'), [1], null, 7));

        self::assertSame(7, $this->capturedJsonObject()['limit']);
    }

    public function testFindPostsToTheEntriesSearchEndpoint(): void
    {
        $this->index($this->clientCapturing(new MockResponse('{"hits":[]}')))->find($this->search());

        self::assertSame('POST', $this->capturedRequest['method']);
        self::assertSame(self::BASE_URL . '/indexes/entries/search', $this->capturedRequest['url']);
    }

    public function testFindReturnsHitIdsInTheEnginesOrder(): void
    {
        $client = new MockHttpClient(new MockResponse(json_encode([
            'hits' => [['id' => 9], ['id' => 3], ['id' => 17]],
        ], JSON_THROW_ON_ERROR)));

        $matches = $this->index($client)->find($this->search());

        self::assertSame([9, 3, 17], $matches->entryIds);
    }

    public function testMatchedWordsAreExtractedFromTheHighlightTagsDeduplicatedCasePreserved(): void
    {
        $client = new MockHttpClient(new MockResponse(json_encode([
            'hits' => [
                [
                    'id' => 1,
                    '_formatted' => [
                        'title' => 'How to [[sfr:hl]]Receive[[/sfr:hl]] a package',
                        'summary' => 'A guide about [[sfr:hl]]Receive[[/sfr:hl]]ing packages, '
                            . '[[sfr:hl]]Widgets[[/sfr:hl]] included.',
                    ],
                ],
                [
                    'id' => 2,
                    '_formatted' => [
                        'title' => 'Some [[sfr:hl]]Widgets[[/sfr:hl]] and gizmos',
                        'summary' => 'No highlight here',
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR)));

        $matches = $this->index($client)->find($this->search());

        // "Receive" appears twice (title + summary of hit 1) and is kept once;
        // case is preserved exactly as the engine highlighted it.
        self::assertSame(['Receive', 'Widgets'], $matches->matchedWords);
    }

    public function testAHitWithNoHighlightsContributesNoMatchedWords(): void
    {
        $client = new MockHttpClient(new MockResponse(json_encode([
            'hits' => [['id' => 1, '_formatted' => ['title' => 'Plain title', 'summary' => 'Plain summary']]],
        ], JSON_THROW_ON_ERROR)));

        $matches = $this->index($client)->find($this->search());

        self::assertSame([], $matches->matchedWords);
    }

    public function testATransportFailureBecomesSearchEngineUnavailable(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            throw new TransportException('Connection refused');
        });

        $this->expectException(SearchEngineUnavailableException::class);
        $this->index($client)->find($this->search());
    }

    public function testATransportFailureCarriesItsCauseAndNoErrorCode(): void
    {
        $cause = new TransportException('Connection refused');
        $client = new MockHttpClient(static function () use ($cause): MockResponse {
            throw $cause;
        });

        try {
            $this->index($client)->find($this->search());
            self::fail('expected the search to fail');
        } catch (SearchEngineUnavailableException $exception) {
            self::assertSame('The search engine did not answer.', $exception->getMessage());
            self::assertSame(0, $exception->getCode());
            self::assertSame($cause, $exception->getPrevious());
        }
    }

    public function testAServerErrorBecomesSearchEngineUnavailable(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 500]));

        $this->expectException(SearchEngineUnavailableException::class);
        $this->index($client)->find($this->search());
    }

    public function testAClientErrorBecomesSearchEngineUnavailable(): void
    {
        $client = new MockHttpClient(new MockResponse('{"message":"bad filter"}', ['http_code' => 400]));

        $this->expectException(SearchEngineUnavailableException::class);
        $this->index($client)->find($this->search());
    }

    public function testAnUnreadableResponseBecomesSearchEngineUnavailable(): void
    {
        $client = new MockHttpClient(new MockResponse('not json'));

        $this->expectException(SearchEngineUnavailableException::class);
        $this->index($client)->find($this->search());
    }

    public function testEveryRequestCarriesTheBearerToken(): void
    {
        $this->index($this->clientCapturing(new MockResponse('{"hits":[]}')))->find($this->search());

        self::assertContains('Authorization: Bearer test-master-key', $this->capturedRequest['headers']);
    }

    public function testFindManySendsOneMultiSearchWithOneQueryPerSearch(): void
    {
        $client = $this->clientCapturing(new MockResponse('{"results":[{"hits":[]},{"hits":[]}]}'));
        $this->index($client)->findMany([
            new IndexSearchModel(SearchTermsModel::fromInput('widgets'), [1, 2], null, 20),
            new IndexSearchModel(SearchTermsModel::fromInput('gizmos '), [1, 2], null, 20),
        ]);

        self::assertSame('POST', $this->capturedRequest['method']);
        self::assertSame(self::BASE_URL . '/multi-search', $this->capturedRequest['url']);
        $queries = $this->capturedQueries();
        self::assertCount(2, $queries);
        self::assertSame('entries', $queries[0]['indexUid']);
        self::assertSame('widgets', $queries[0]['q']);
        self::assertSame('"gizmos"', $queries[1]['q']);
    }

    public function testFindManyMapsResultSetsBackToTheQueryOrder(): void
    {
        $client = $this->clientCapturing(new MockResponse(
            '{"results":[{"hits":[{"id":7}]},{"hits":[{"id":9},{"id":11}]}]}',
        ));
        $matches = $this->index($client)->findMany([
            new IndexSearchModel(SearchTermsModel::fromInput('widgets'), [1], null, 20),
            new IndexSearchModel(SearchTermsModel::fromInput('gizmos'), [1], null, 20),
        ]);

        self::assertSame([7], $matches[0]->entryIds);
        self::assertSame([9, 11], $matches[1]->entryIds);
    }

    public function testFindManyIgnoresResultEntriesThatAreNotResultSets(): void
    {
        $client = $this->clientCapturing(new MockResponse(
            '{"results":[{"hits":[{"id":7}]},"junk",{"hits":[{"id":9}]}]}',
        ));
        $matches = $this->index($client)->findMany([
            new IndexSearchModel(SearchTermsModel::fromInput('widgets'), [1], null, 20),
            new IndexSearchModel(SearchTermsModel::fromInput('gizmos'), [1], null, 20),
        ]);

        self::assertSame([0, 1], array_keys($matches));
        self::assertSame([7], $matches[0]->entryIds);
        self::assertSame([9], $matches[1]->entryIds);
    }

    public function testFindManyRaisesWhenTheResultCountDoesNotMatchTheQueryCount(): void
    {
        $client = $this->clientCapturing(new MockResponse('{"results":[{"hits":[]}]}'));

        $this->expectException(SearchEngineUnavailableException::class);
        $this->index($client)->findMany([
            new IndexSearchModel(SearchTermsModel::fromInput('widgets'), [1], null, 20),
            new IndexSearchModel(SearchTermsModel::fromInput('gizmos'), [1], null, 20),
        ]);
    }

    public function testFindManyRaisesOnATransportFailure(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            throw new TransportException('boom');
        });

        $this->expectException(SearchEngineUnavailableException::class);
        $this->index($client)->findMany([new IndexSearchModel(SearchTermsModel::fromInput('widgets'), [1], null, 20)]);
    }

    public function testFindManyReturnsNothingForNoSearchesWithoutCallingTheEngine(): void
    {
        self::assertSame([], $this->index($this->clientThatMustNotBeCalled())->findMany([]));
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
