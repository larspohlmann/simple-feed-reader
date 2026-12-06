<?php

declare(strict_types=1);

namespace App\Service\Library\SavedPosts;

use App\Entity\Entry;
use App\Enum\SourceFormat;
use App\Repository\RetentionRepository;
use App\Service\Library\Search\EntryIndexer;

final readonly class SavedPostDiscard
{
    public function __construct(
        private RetentionRepository $retention,
        private EntryIndexer $indexer,
    ) {
    }

    public function deleteIfUnprotected(Entry $entry): bool
    {
        if (!SourceFormat::isSaved($entry->getFeed()->getSourceFormat())) {
            return false;
        }
        $deletedIds = $this->retention->deleteUnprotectedEntries([$entry->requireId()]);
        $this->indexer->forget($deletedIds);

        return [] !== $deletedIds;
    }
}
