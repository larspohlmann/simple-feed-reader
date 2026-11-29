<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

use App\Enum\MutedTermKind;

final readonly class MutedTermDefinitionModel
{
    public function __construct(
        public MutedTermKind $kind,
        public string $term,
    ) {
    }
}
