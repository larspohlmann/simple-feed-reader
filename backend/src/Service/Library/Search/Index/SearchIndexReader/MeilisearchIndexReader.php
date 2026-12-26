<?php

declare(strict_types=1);

namespace App\Service\Library\Search\Index\SearchIndexReader;

use App\Pagination\EntryCursor;
use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\Index\MeilisearchRequests;
use App\Service\Library\Search\Index\Model\IndexMatchesModel;
use App\Service\Library\Search\Index\Model\IndexSearchModel;
use App\Service\Library\Search\Model\SearchTermsModel;

/** The search side of Meilisearch's wire format (docs/meilisearch-wire-format.md). */
final readonly class MeilisearchIndexReader implements SearchIndexReaderInterface
{
    /**
     * Sentinels, not <mark>: a feed body can contain a literal "<mark>", which would fake or hide a match in
     * extractHighlightedWords(). Distinct open and close strings let the pattern require both ends.
     */
    private const string HIGHLIGHT_START = '[[sfr:hl]]';
    private const string HIGHLIGHT_END = '[[/sfr:hl]]';

    public function __construct(private MeilisearchRequests $requests)
    {
    }

    public function find(IndexSearchModel $search): IndexMatchesModel
    {
        $body = $this->requests->fetchBody('POST', '/indexes/' . MeilisearchRequests::INDEX . '/search', [
            'json' => $this->searchPayload($search),
        ]);

        return $this->matchesFromResponse($body);
    }

    /**
     * @param list<IndexSearchModel> $searches
     *
     * @return list<IndexMatchesModel>
     */
    public function findMany(array $searches): array
    {
        if ($searches === []) {
            return [];
        }

        $body = $this->requests->fetchBody('POST', '/multi-search', [
            'json' => ['queries' => array_map($this->multiSearchQuery(...), $searches)],
        ]);

        return $this->manyMatchesFromResponse($body, \count($searches));
    }

    /**
     * @return array<string, mixed>
     */
    private function searchPayload(IndexSearchModel $search): array
    {
        return [
            'q' => $this->buildQueryString($search->terms),
            'filter' => $this->buildFilter($search),
            'sort' => ['effectiveDate:' . $search->order->value, 'id:' . $search->order->value],
            // Every term must match; the default ("last") drops trailing terms until something matches.
            'matchingStrategy' => 'all',
            'limit' => $search->limit,
            // `_formatted` carries title and summary from attributesToHighlight alone; only the position is retrieved.
            'attributesToRetrieve' => ['id', 'effectiveDate'],
            'attributesToHighlight' => ['title', 'summary'],
            'highlightPreTag' => self::HIGHLIGHT_START,
            'highlightPostTag' => self::HIGHLIGHT_END,
        ];
    }

    /**
     * Whole-word quotes each term: a bare term also matches by prefix and typo ("punk" found "Pünktlichkeit", #450).
     * Phrase quotes the whole term, Meilisearch's way of asking for the words in order and adjacent.
     */
    private function buildQueryString(SearchTermsModel $terms): string
    {
        $words = array_map(self::withoutPhraseDelimiters(...), $terms->terms);

        if ($terms->isPhrase) {
            return '"' . implode(' ', $words) . '"';
        }

        if (!$terms->isWholeWord) {
            return implode(' ', $words);
        }

        return implode(' ', array_map(static fn (string $word): string => '"' . $word . '"', $words));
    }

    /** A double quote would close a phrase early; as a space it is a word boundary, as in the LIKE engine. */
    private static function withoutPhraseDelimiters(string $term): string
    {
        return str_replace('"', ' ', $term);
    }

    /** @return array<string, mixed> */
    private function multiSearchQuery(IndexSearchModel $search): array
    {
        return ['indexUid' => MeilisearchRequests::INDEX, ...$this->searchPayload($search)];
    }

    private function buildFilter(IndexSearchModel $search): string
    {
        $clauses = [];
        if ($search->feedIds !== null) {
            $clauses[] = sprintf('feedId IN [%s]', implode(',', $search->feedIds));
        }
        if ($search->entryIds !== null) {
            $clauses[] = sprintf('id IN [%s]', implode(',', $search->entryIds));
        }
        if ($search->cursor !== null) {
            $clauses[] = sprintf(
                '(effectiveDate %3$s %1$d OR (effectiveDate = %1$d AND id %3$s %2$d))',
                $search->cursor->sortInstant->getTimestamp(),
                $search->cursor->id,
                $search->order->strictlyAfter(),
            );
        }

        return implode(' AND ', $clauses);
    }

    private function matchesFromResponse(string $body): IndexMatchesModel
    {
        $decoded = json_decode($body, true);
        if (!\is_array($decoded) || !isset($decoded['hits']) || !\is_array($decoded['hits'])) {
            throw new SearchEngineUnavailableException('The search engine answered with an unreadable response.');
        }

        return $this->matchesFromHits($decoded['hits']);
    }

    /** @return list<IndexMatchesModel> */
    private function manyMatchesFromResponse(string $body, int $expected): array
    {
        $decoded = json_decode($body, true);
        if (!\is_array($decoded) || !isset($decoded['results']) || !\is_array($decoded['results'])) {
            throw new SearchEngineUnavailableException('The search engine answered with an unreadable response.');
        }

        /** @var list<array<mixed>> $results */
        $results = array_values(array_filter(
            $decoded['results'],
            static fn (mixed $result): bool => \is_array($result),
        ));
        if (\count($results) !== $expected) {
            throw new SearchEngineUnavailableException(
                'The search engine returned a different number of result sets than queries.',
            );
        }

        return array_map(function (array $result): IndexMatchesModel {
            $hits = isset($result['hits']) && \is_array($result['hits']) ? $result['hits'] : [];

            return $this->matchesFromHits($hits);
        }, $results);
    }

    /**
     * @param array<mixed> $rawHits
     */
    private function matchesFromHits(array $rawHits): IndexMatchesModel
    {
        /** @var list<array<mixed>> $hits */
        $hits = array_values(array_filter($rawHits, static fn (mixed $hit): bool => \is_array($hit)));

        return new IndexMatchesModel(
            $this->collectEntryIds($hits),
            $this->collectMatchedWords($hits),
            self::parsePosition(array_last($hits) ?? []),
        );
    }

    /** @param array<mixed> $hit */
    private static function parsePosition(array $hit): ?EntryCursor
    {
        $id = $hit['id'] ?? null;
        $timestamp = $hit['effectiveDate'] ?? null;
        if (!\is_int($id) || !\is_int($timestamp)) {
            return null;
        }

        return new EntryCursor(new \DateTimeImmutable('@' . $timestamp), $id);
    }

    /**
     * @param list<array<mixed>> $hits
     *
     * @return list<int>
     */
    private function collectEntryIds(array $hits): array
    {
        $ids = [];
        foreach ($hits as $hit) {
            if (isset($hit['id']) && \is_int($hit['id'])) {
                $ids[] = $hit['id'];
            }
        }

        return $ids;
    }

    /**
     * @param list<array<mixed>> $hits
     *
     * @return list<string>
     */
    private function collectMatchedWords(array $hits): array
    {
        $words = [];
        foreach ($hits as $hit) {
            $formatted = $hit['_formatted'] ?? null;
            if (!\is_array($formatted)) {
                continue;
            }

            foreach (['title', 'summary'] as $field) {
                if (isset($formatted[$field]) && \is_string($formatted[$field])) {
                    array_push($words, ...$this->extractHighlightedWords($formatted[$field]));
                }
            }
        }

        // Deduplicated case-preserved: the same word can be highlighted in
        // both title and summary of one hit, or across several hits, and the
        // client only needs to know once that it was matched.
        return array_values(array_unique($words));
    }

    /** @return list<string> */
    private function extractHighlightedWords(string $formattedField): array
    {
        // Non-greedy: a greedy capture would swallow the text between two separate matches.
        $pattern = '/' . preg_quote(self::HIGHLIGHT_START, '/') . '(.*?)' . preg_quote(self::HIGHLIGHT_END, '/') . '/';
        preg_match_all($pattern, $formattedField, $matches);

        /** @var list<string> $captured */
        $captured = $matches[1];

        return $captured;
    }
}
