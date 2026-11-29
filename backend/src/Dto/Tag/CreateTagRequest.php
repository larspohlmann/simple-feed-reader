<?php

declare(strict_types=1);

namespace App\Dto\Tag;

use App\Dto\Constraint\HexColor;
use App\Dto\Constraint\MaterialSymbolName;
use App\Service\Library\Tag\Model\TagDetailsModel;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateTagRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(min: 1, max: 100)]
        public string $name = '',
        #[HexColor]
        public ?string $color = null,
        #[MaterialSymbolName]
        public ?string $icon = null,
        #[Assert\Positive]
        public ?int $parentId = null,
    ) {
    }

    public function toDetails(): TagDetailsModel
    {
        return new TagDetailsModel(
            name: $this->name,
            color: $this->color,
            icon: $this->icon,
            parentId: $this->parentId,
        );
    }
}
