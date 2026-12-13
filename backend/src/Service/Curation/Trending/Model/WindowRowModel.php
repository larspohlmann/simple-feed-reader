<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

final readonly class WindowRowModel
{
    public function __construct(
        public WindowEntryModel $entry,
        public \DateTimeImmutable $createdAt,
        public ?StoredEntryAnalysisModel $storedAnalysis,
    ) {
    }
}
