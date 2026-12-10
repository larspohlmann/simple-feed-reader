<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\SavedSearch;

/**
 * One of the account's saved searches.
 */
final readonly class SavedSearchLine implements BackupLineInterface
{
    public function __construct(
        public string $term,
        public bool $wholeWord,
        public bool $phrase,
        public int $position,
    ) {
    }

    public static function fromSavedSearch(SavedSearch $savedSearch): self
    {
        return new self(
            term: $savedSearch->getTerm(),
            wholeWord: $savedSearch->isWholeWord(),
            phrase: $savedSearch->isPhrase(),
            position: $savedSearch->getPosition(),
        );
    }
}
