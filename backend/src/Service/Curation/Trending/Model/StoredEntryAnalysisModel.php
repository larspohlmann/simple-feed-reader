<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

/** One entry's analysis as the shared store holds it, still encoded. */
final readonly class StoredEntryAnalysisModel
{
    public function __construct(
        public string $inputHash,
        public string $payload,
        public \DateTimeImmutable $analysedAt,
    ) {
    }
}
