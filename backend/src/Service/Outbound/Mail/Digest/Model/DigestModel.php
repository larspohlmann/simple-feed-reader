<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

final readonly class DigestModel
{
    /** @param list<DigestPartModel> $parts */
    public function __construct(
        public array $parts,
        public int $totalCount,
        public string $openReaderUrl,
    ) {
    }
}
