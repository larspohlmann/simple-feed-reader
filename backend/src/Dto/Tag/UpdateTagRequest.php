<?php

declare(strict_types=1);

namespace App\Dto\Tag;

use App\Dto\Constraint\HexColor;
use App\Dto\Constraint\MaterialSymbolName;
use App\Entity\InclusionChange;
use App\Service\Library\Tag\Model\TagDetailsModel;
use Symfony\Component\Validator\Constraints as Assert;

/** Every detail is required, as a missing parentId would read as null and un-parent the tag; a missing switch stays. */
final readonly class UpdateTagRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(min: 1, max: 100)]
        public string $name,
        #[HexColor]
        public ?string $color,
        #[MaterialSymbolName]
        public ?string $icon,
        #[Assert\Positive]
        public ?int $parentId,
        public ?bool $includeInAllItems = null,
        public ?bool $includeInForYou = null,
        public ?bool $includeInSavedSearches = null,
        public ?bool $includeInTrending = null,
        public ?bool $includeInYourStream = null,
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

    public function toInclusions(): InclusionChange
    {
        return new InclusionChange(
            allItems: $this->includeInAllItems,
            forYou: $this->includeInForYou,
            savedSearches: $this->includeInSavedSearches,
            trending: $this->includeInTrending,
            yourStream: $this->includeInYourStream,
        );
    }
}
