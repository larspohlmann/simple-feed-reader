<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\InclusionSwitches;
use App\Entity\Tag;
use App\Service\Operations\Backup\Support\InclusionSwitchWire;

/**
 * One of the account's tags.
 */
final readonly class TagLine implements BackupLineInterface
{
    /** @noinspection AutowireWrongClass Built with new, never autowired */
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

    /**
     * @param array<string, mixed> $decoded
     *
     * @return array<string, mixed>
     */
    public static function resolveWire(array $decoded): array
    {
        return InclusionSwitchWire::foldSwitches($decoded);
    }
}
