<?php

declare(strict_types=1);

namespace App\Service\Library\Search\Model;

final readonly class SearchIndexRebuildModel
{
    public function __construct(
        public int $indexedCount,
        public int $resetMarkCount,
    ) {
    }
}
