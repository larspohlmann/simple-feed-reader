<?php

declare(strict_types=1);

namespace App\Service\Outbound\Fetch\Model;

final readonly class FetchResponseModel
{
    private function __construct(
        public bool $notModified,
        public string $finalUrl,
        public bool $permanentRedirect,
        private ?string $body,
        public ?string $etag,
        public ?string $lastModified,
        public int $freshForSeconds,
    ) {
    }

    public static function fetched(
        string $finalUrl,
        bool $permanentRedirect,
        string $body,
        ?string $etag,
        ?string $lastModified,
        int $freshForSeconds = 0,
    ): self {
        return new self(false, $finalUrl, $permanentRedirect, $body, $etag, $lastModified, $freshForSeconds);
    }

    public static function notModified(
        string $finalUrl,
        bool $permanentRedirect,
        ?string $etag,
        ?string $lastModified,
        int $freshForSeconds = 0,
    ): self {
        return new self(true, $finalUrl, $permanentRedirect, null, $etag, $lastModified, $freshForSeconds);
    }

    public function modifiedBody(): string
    {
        return $this->body ?? throw new \LogicException('A not-modified response carries no body.');
    }
}
