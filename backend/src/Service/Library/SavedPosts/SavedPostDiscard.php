<?php

declare(strict_types=1);

namespace App\Service\Library\SavedPosts;

use App\Entity\Entry;
use App\Enum\SourceFormat;
use App\Repository\RetentionRepository;
use App\Service\Library\Search\EntryIndexer;

/** A saved feed's post goes on the tap that clears its last favourite, kept or share (#2756). */
final readonly class SavedPostDiscard
{
    public function __construct(
        private RetentionRepository $retention,
        private EntryIndexer $indexer,
    ) {
    }

    /** @return bool whether the entry was deleted */
    public function deleteIfUnsaved(Entry $entry): bool
    {
        if (!SourceFormat::isSaved($entry->getFeed()->getSourceFormat())) {
            return false;
        }
        $deletedIds = $this->retention->deleteUnprotectedEntries([$entry->requireId()]);
        $this->indexer->forget($deletedIds);

        return [] !== $deletedIds;
    }
}
