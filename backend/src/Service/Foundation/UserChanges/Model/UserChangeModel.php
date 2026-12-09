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

    /** An entry-state change whose state reads back no flag counts as no known kind, so a reader misses. */
    public function hasKind(UserChangeKind $kind): bool
    {
        return $this->kind === $kind
            && ($kind !== UserChangeKind::EntryState || $this->entryState?->hasFlag() === true);
    }
}
