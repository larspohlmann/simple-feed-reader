<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

final readonly class DigestImageModel
{
    public function __construct(public string $bytes, public string $contentType)
    {
    }

    /** @return array{contentType: string, bytes: string} */
    public function toCacheEntry(): array
    {
        return ['contentType' => $this->contentType, 'bytes' => $this->bytes];
    }

    public static function fromCacheEntryOrNull(mixed $stored): ?self
    {
        if (!\is_array($stored)) {
            return null;
        }
        $bytes = $stored['bytes'] ?? null;
        $contentType = $stored['contentType'] ?? null;
        if (!\is_string($bytes) || !\is_string($contentType)) {
            return null;
        }

        return new self($bytes, $contentType);
    }
}
