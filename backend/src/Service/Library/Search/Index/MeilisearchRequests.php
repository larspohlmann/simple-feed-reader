<?php

declare(strict_types=1);

namespace App\Service\Library\Search\Index;

use App\Service\Library\Search\Exception\SearchEngineUnavailableException;
use App\Service\Library\Search\SearchEngineCapability;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends one request to Meilisearch (docs/meilisearch-wire-format.md), spoken as plain JSON over HttpClientInterface
 * rather than through the vendor SDK.
 */
final readonly class MeilisearchRequests
{
    public const string INDEX = 'entries';

    /** A local container with the database as fallback: a hung request must fail fast, not hold a search open. */
    private const float TIMEOUT_SECONDS = 3.0;

    public function __construct(
        private HttpClientInterface $httpClient,
        private SearchEngineCapability $capability,
    ) {
    }

    /**
     * Sends, reads the whole body, and turns a transport failure or a non-2xx status into the one exception every
     * caller handles.
     *
     * @param array<string, mixed> $options
     *
     * @throws SearchEngineUnavailableException
     */
    public function fetchBody(string $method, string $path, array $options = []): string
    {
        try {
            $response = $this->httpClient->request($method, $this->capability->url() . $path, [
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => 'Bearer ' . $this->capability->key(),
                ],
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
                'max_redirects' => 0,
                ...$options,
            ]);

            $status = $response->getStatusCode();
            if ($status >= Response::HTTP_MULTIPLE_CHOICES) {
                throw new SearchEngineUnavailableException(sprintf(
                    'The search engine answered with status %d.',
                    $status,
                ));
            }

            return $response->getContent();
        } catch (ExceptionInterface $exception) {
            throw new SearchEngineUnavailableException('The search engine did not answer.', 0, $exception);
        }
    }
}
