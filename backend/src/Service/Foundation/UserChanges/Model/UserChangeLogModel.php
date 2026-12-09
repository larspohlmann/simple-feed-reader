<?php

declare(strict_types=1);

namespace App\Service\Foundation\UserChanges\Model;

use App\Enum\UserChangeKind;

final readonly class UserChangeLogModel
{
    /** @param list<UserChangeModel> $changes ascending by id */
    public function __construct(
        public array $changes,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->changes === [];
    }

    public function hasOnly(UserChangeKind $kind): bool
    {
        foreach ($this->changes as $change) {
            if (!$change->hasKind($kind)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<int, RecordedEntryStateModel> the latest known flags by entry id */
    public function collectEntryStates(): array
    {
        $states = [];
        foreach ($this->changes as $change) {
            $state = $change->entryState;
            if ($state === null) {
                continue;
            }
            $earlier = $states[$state->entryId] ?? null;
            $states[$state->entryId] = new RecordedEntryStateModel(
                $state->entryId,
                $state->isHidden ?? $earlier?->isHidden,
                $state->isViewed ?? $earlier?->isViewed,
            );
        }

        return $states;
    }
}
