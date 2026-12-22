<?php

declare(strict_types=1);

namespace App\Service\Outbound\Fetch\Model;

use App\Service\Outbound\Fetch\Pass\StreamedBody;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;

final readonly class ApiRequestModel
{
    /**
     * @param array<string, string>     $headers
     * @param array<string, mixed>|null $json
     * @param string|StreamedBody|null  $body raw bytes, never set together with $json
     */
    private function __construct(
        public string $method,
        public string $url,
        public array $headers,
        public ?array $json,
        public string|StreamedBody|null $body,
        public float $timeoutSeconds = ApiBudgetModel::STANDARD_TIMEOUT_SECONDS,
        public float $maxDurationSeconds = ApiBudgetModel::STANDARD_MAX_DURATION_SECONDS,
        private bool $changesNothing = false,
    ) {
    }

    /** @param array<string, string> $headers */
    public static function get(string $url, array $headers = []): self
    {
        return new self('GET', $url, $headers, null, null);
    }

    /** @param array<string, string> $headers */
    public static function post(string $url, array $headers = []): self
    {
        return new self('POST', $url, $headers, null, null);
    }

    /** @param array<string, string> $headers */
    public static function delete(string $url, array $headers = []): self
    {
        return new self('DELETE', $url, $headers, null, null);
    }

    /**
     * @param array<string, mixed>  $json
     * @param array<string, string> $headers
     */
    public static function postJson(string $url, array $json, array $headers = []): self
    {
        return new self('POST', $url, $headers, $json, null);
    }

    public static function postBytes(string $url, string $bytes, string $contentType): self
    {
        return new self('POST', $url, ['Content-Type' => $contentType], null, $bytes);
    }

    public static function postStreamedForm(string $url, FormDataPart $form): self
    {
        $body = StreamedBody::fromForm($form);
        $headers = [
            'Content-Type' => $form->getPreparedHeaders()->get('Content-Type')?->getBodyAsString()
                ?? 'multipart/form-data',
            'Content-Length' => (string) $body->contentLength(),
        ];

        return new self('POST', $url, $headers, null, $body);
    }

    /** @param array<string, string> $headers */
    #[\NoDiscard]
    public function withHeaders(array $headers): self
    {
        return clone($this, ['headers' => [...$this->headers, ...$headers]]);
    }

    #[\NoDiscard]
    public function waitingUpTo(float $timeoutSeconds): self
    {
        return clone($this, [
            'timeoutSeconds' => $timeoutSeconds,
            'maxDurationSeconds' => ApiBudgetModel::computeMaxDuration($timeoutSeconds),
        ]);
    }

    /** An upload counts as idle time, since only an answer is activity: both limits cover the whole transfer. */
    #[\NoDiscard]
    public function transferringUpTo(float $seconds): self
    {
        return clone($this, ['timeoutSeconds' => $seconds, 'maxDurationSeconds' => $seconds]);
    }

    #[\NoDiscard]
    public function changingNothing(): self
    {
        return clone($this, ['changesNothing' => true]);
    }

    public function isRead(): bool
    {
        return RepeatSafety::Repeatable === $this->repeatSafety();
    }

    public function repeatSafety(): RepeatSafety
    {
        return $this->changesNothing ? RepeatSafety::Repeatable : RepeatSafety::fromMethod($this->method);
    }

    public function host(): string
    {
        return (string) parse_url($this->url, PHP_URL_HOST);
    }
}
