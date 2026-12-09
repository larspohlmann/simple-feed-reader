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
}
