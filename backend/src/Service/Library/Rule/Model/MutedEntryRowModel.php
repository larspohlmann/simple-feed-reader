<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Model;

final readonly class MutedEntryRowModel
{
    public function __construct(
        public int $userId,
        public int $entryId,
        public int $ruleId,
    ) {
    }
}
