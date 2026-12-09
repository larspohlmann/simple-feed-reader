<?php

declare(strict_types=1);

namespace App\Service\Foundation\UserChanges\Model;

use App\Enum\UserChangeKind;

final readonly class UserChangeModel
{
    public function __construct(
        public int $id,
        public UserChangeKind $kind,
        public ?RecordedEntryStateModel $entryState,
    ) {
    }

    /** An entry-state change whose state did not read back counts as no known kind, so a reader misses. */
    public function hasKind(UserChangeKind $kind): bool
    {
        return $this->kind === $kind && ($kind !== UserChangeKind::EntryState || $this->entryState !== null);
    }
}
