<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

final readonly class DigestGroupModel
{
    /** @param list<DigestEntryModel> $entries */
    public function __construct(
        public string $title,
        public int $totalCount,
        public array $entries,
        public string $moreUrl,
    ) {
    }

    public function countRemaining(): int
    {
        return $this->totalCount - \count($this->entries);
    }
}
