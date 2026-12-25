<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

final readonly class DigestSectionModel
{
    /**
     * @param string              $morePath the reader page with the rest, below the base URL
     * @param non-empty-list<int> $entryIds every new post in the order to show, not capped; copies folded, muted ones
     *                                      left out
     */
    public function __construct(
        public string $title,
        public string $morePath,
        public array $entryIds,
    ) {
    }
}
