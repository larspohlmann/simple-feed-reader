<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Model;

use App\Service\Library\Mute\Model\MutedTermDefinitionModel;

final readonly class MutedTermLineModel
{
    /** @param list<string>|null $feedUrls null for a term on all feeds, empty for one with no feed left */
    public function __construct(
        public MutedTermDefinitionModel $definition,
        public ?array $feedUrls,
    ) {
    }
}
