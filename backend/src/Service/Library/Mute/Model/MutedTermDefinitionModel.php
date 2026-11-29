<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

use App\Enum\MutedTermKind;

/** A term as the user typed it, trimmed: what a request or a backup line adds and what a muted entry names. */
final readonly class MutedTermDefinitionModel
{
    public string $term;

    public function __construct(
        public MutedTermKind $kind,
        string $term,
    ) {
        $this->term = trim($term);
    }
}
