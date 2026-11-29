<?php

declare(strict_types=1);

namespace App\Dto\MutedTerm;

use App\Entity\MutedTerm;
use App\Enum\MutedTermKind;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class MutedTermRequest
{
    public function __construct(
        #[Assert\Choice(choices: ['words', 'account'])]
        public string $kind = '',
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: MutedTerm::TERM_MAX_LENGTH, normalizer: 'trim')]
        public string $term = '',
    ) {
    }

    public function toDefinition(): MutedTermDefinitionModel
    {
        return new MutedTermDefinitionModel(MutedTermKind::from($this->kind), trim($this->term));
    }
}
