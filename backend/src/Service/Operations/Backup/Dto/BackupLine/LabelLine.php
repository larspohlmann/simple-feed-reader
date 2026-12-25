<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\Label;
use App\Entity\LabelPositions;
use App\Entity\LabelStyle;
use App\Service\Operations\Backup\Dto\RestoreGate\RestoreGateInterface;
use App\Service\Operations\Backup\Exception\InvalidBackupException;

final readonly class LabelLine implements BackupLineInterface, RestoreGateInterface
{
    public function __construct(
        public string $name,
        public int $position,
        public ?string $color,
        public ?string $icon,
        public ?int $favoritesPosition = null,
        public ?int $keptPosition = null,
    ) {
    }

    public static function fromLabel(Label $label): self
    {
        $style = $label->getStyle();

        $positions = $label->getPositions();

        return new self(
            name: $label->getName(),
            position: $positions->labeled,
            color: $style->color,
            icon: $style->icon,
            favoritesPosition: $positions->favorites,
            keptPosition: $positions->kept,
        );
    }

    public function style(): LabelStyle
    {
        return new LabelStyle(color: $this->color, icon: $this->icon);
    }

    public function positions(): LabelPositions
    {
        return new LabelPositions(
            labeled: $this->position,
            favorites: $this->favoritesPosition ?? $this->position,
            kept: $this->keptPosition ?? $this->position,
        );
    }

    #[\Override]
    #[\NoDiscard]
    public function requireRestorable(): static
    {
        $name = trim($this->name);
        if ('' === $name || mb_strlen($name) > Label::NAME_MAX_LENGTH) {
            throw new InvalidBackupException(sprintf(
                'Field "name" of a label must hold 1 to %d characters.',
                Label::NAME_MAX_LENGTH,
            ));
        }

        return clone($this, ['name' => $name]);
    }
}
