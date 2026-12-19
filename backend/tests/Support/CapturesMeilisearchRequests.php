<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

trait CapturesMeilisearchRequests
{
    private const string BASE_URL = 'http://meilisearch.test:7700';
    private const string API_KEY = 'test-master-key';

    /** @var array{method: string, url: string, body: ?string, headers: list<string>} */
    private array $capturedRequest = ['method' => '', 'url' => '', 'body' => null, 'headers' => []];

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
}
