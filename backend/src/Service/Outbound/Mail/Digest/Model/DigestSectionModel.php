<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

final readonly class DigestSectionModel
{
    /**
     * Both paths are below the base URL, without a leading slash.
     *
     * @param string              $partTitleKey the `emails` translation key of the part the section stands in
     * @param string              $morePath     the reader page with the rest
     * @param non-empty-list<int> $entryIds     every new post in the order to show, each once, not capped; copies
     *                                          folded, muted ones left out
     * @param ?string             $overviewPath the reader page for a whole mail; null when this section names none
     */
    public function __construct(
        public string $partTitleKey,
        public string $title,
        public string $morePath,
        public array $entryIds,
        public ?string $overviewPath = null,
    ) {
    }
}
