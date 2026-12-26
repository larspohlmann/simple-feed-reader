<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

final readonly class DealtSectionModel
{
    /** @param list<int> $shownIds */
    public function __construct(
        public DigestSectionModel $section,
        public array $shownIds,
        public int $totalCount,
    ) {
    }
}
