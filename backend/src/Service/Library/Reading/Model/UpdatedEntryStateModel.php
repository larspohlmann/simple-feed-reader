<?php

declare(strict_types=1);

namespace App\Service\Library\Reading\Model;

use App\Entity\EntryState;

/** An entry's state after a change, with its share, which lives apart from the state row, and whether the entry went. */
final readonly class UpdatedEntryStateModel
{
    public function __construct(
        public EntryState $state,
        public ?\DateTimeImmutable $sharedAt,
        public bool $isDeleted,
    ) {
    }
}
