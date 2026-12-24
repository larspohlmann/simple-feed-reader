<?php

declare(strict_types=1);

namespace App\Dto\Entry;

use App\Exception\ValidationException;

/** What the muted list reads from its query string (#2649): `muted=1`, narrowed to one rule by `mutedTerm`. */
final readonly class MutedListParameters
{
    public function __construct(
        public bool $muted = false,
        public ?int $mutedTerm = null,
    ) {
    }

    /**
     * @throws ValidationException when a rule narrows a list that is not the muted one
     */
    public function ensureRuleNarrowsMutedList(): void
    {
        if ($this->mutedTerm !== null && !$this->muted) {
            throw new ValidationException(['mutedTerm' => ['mutedTerm needs muted=1.']]);
        }
    }
}
