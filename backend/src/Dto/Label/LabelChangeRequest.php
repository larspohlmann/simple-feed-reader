<?php

declare(strict_types=1);

namespace App\Dto\Label;

use App\Dto\Constraint\HexColor;
use App\Dto\Constraint\MaterialSymbolName;
use App\Entity\Label;
use App\Entity\LabelStyle;
use App\Service\Library\Label\Model\LabelChangeModel;
use Symfony\Component\Validator\Constraints as Assert;

/** Every detail is required, as a missing colour or icon would read as null and clear the style. */
final readonly class LabelChangeRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: Label::NAME_MAX_LENGTH, normalizer: 'trim')]
        public string $name,
        #[HexColor]
        public ?string $color,
        #[MaterialSymbolName]
        public ?string $icon,
    ) {
    }

    public function toChange(): LabelChangeModel
    {
        return new LabelChangeModel(trim($this->name), new LabelStyle($this->color, $this->icon));
    }
}
