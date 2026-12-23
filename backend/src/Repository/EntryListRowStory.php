<?php

declare(strict_types=1);

namespace App\Repository;

final readonly class EntryListRowStory
{
    public function __construct(
        public int $id,
        public int $entryCount,
    ) {
    }
}
