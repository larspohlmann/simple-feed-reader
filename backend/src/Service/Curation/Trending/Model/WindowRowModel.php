<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

/** A window entry with what the incremental build knows about it: when it arrived, and its stored analysis. */
final readonly class WindowRowModel
{
    public function __construct(
        public WindowEntryModel $entry,
        public \DateTimeImmutable $createdAt,
        public ?StoredEntryAnalysisModel $storedAnalysis,
    ) {
    }
}
