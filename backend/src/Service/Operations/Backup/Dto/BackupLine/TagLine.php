<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\InclusionSwitches;
use App\Entity\Tag;

/**
 * One of the account's tags.
 */
final readonly class TagLine implements BackupLineInterface
{
    public function __construct(
        public string $name,
        public ?string $color,
        public ?string $icon,
        public int $position,
        public ?string $parent = null,
        public InclusionSwitches $inclusions = new InclusionSwitches(),
    ) {
    }

    public static function fromTag(Tag $tag): self
    {
        return new self(
            name: $tag->getName(),
            color: $tag->getColor(),
            icon: $tag->getIcon(),
            position: $tag->getPosition(),
            parent: $tag->getParent()?->getName(),
            inclusions: $tag->getInclusions(),
        );
    }
}
