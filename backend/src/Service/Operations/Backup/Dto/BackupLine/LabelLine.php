<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\Label;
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
    ) {
    }

    public static function fromLabel(Label $label): self
    {
        $style = $label->getStyle();

        return new self(
            name: $label->getName(),
            position: $label->getPositions()->labeled,
            color: $style->color,
            icon: $style->icon,
        );
    }

    public function style(): LabelStyle
    {
        return new LabelStyle(color: $this->color, icon: $this->icon);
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
