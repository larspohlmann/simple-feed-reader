<?php

declare(strict_types=1);

namespace App\Dto\Label;

use App\Entity\Label;
use App\Entity\LabelStyle;
use App\Service\Library\Label\Model\LabelChangeModel;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class LabelChangeRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: Label::NAME_MAX_LENGTH, normalizer: 'trim')]
        public string $name = '',
        #[Assert\Length(max: 20)]
        #[Assert\Regex(pattern: '/^#[0-9a-fA-F]{6}$/', message: 'Color must be a hex value like #ff8800.')]
        public ?string $color = null,
        #[Assert\Length(max: 64)]
        #[Assert\Regex(pattern: '/^[a-z0-9_]+$/', message: 'Icon must be a Material Symbol name.')]
        public ?string $icon = null,
    ) {
    }

    public function toChange(): LabelChangeModel
    {
        return new LabelChangeModel(trim($this->name), new LabelStyle($this->color, $this->icon));
    }
}
