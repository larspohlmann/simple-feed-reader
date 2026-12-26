<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

final readonly class DigestImageSetModel
{
    /**
     * @param list<EmbeddedImageModel> $images      the parts the mail carries
     * @param array<string, string>    $sourceByUrl what the markup names as `src`, by source URL
     */
    public function __construct(
        public array $images,
        private array $sourceByUrl,
    ) {
    }

    public function findSource(?string $url): ?string
    {
        return $url === null ? null : ($this->sourceByUrl[$url] ?? null);
    }
}
