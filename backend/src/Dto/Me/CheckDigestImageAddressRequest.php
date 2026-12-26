<?php

declare(strict_types=1);

namespace App\Dto\Me;

use App\Dto\Constraint\DigestImageAddress;

/** Mapped with {@see \App\Http\FullReplacePayload::CONTEXT}, or a missing `imageBaseUrl` reads as null. */
final readonly class CheckDigestImageAddressRequest
{
    public function __construct(
        #[DigestImageAddress]
        public ?string $imageBaseUrl,
    ) {
    }

    public function toImageBaseUrl(): ?string
    {
        return DigestImageAddress::normalizeAddress($this->imageBaseUrl);
    }
}
