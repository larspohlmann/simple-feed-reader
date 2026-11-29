<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto;

use App\Entity\Label;
use App\Entity\LabelStyle;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Support\BackupLineFormat;
use App\Service\Operations\Backup\Support\BackupSchema;
use App\Service\Operations\Backup\Support\LineField;

final readonly class LabelLine
{
    public function __construct(
        public string $name,
        public int $position,
        public LabelStyle $style = new LabelStyle(),
    ) {
    }

    /**
     * @param array<string, mixed> $line
     */
    public static function fromLine(array $line): self
    {
        return new self(
            name: self::requireName($line),
            position: LineField::int($line, 'position'),
            style: new LabelStyle(
                color: LineField::stringOrNull($line, 'color'),
                icon: LineField::stringOrNull($line, 'icon'),
            ),
        );
    }

    public static function fromLabel(Label $label): self
    {
        return new self(name: $label->getName(), position: $label->getPosition(), style: $label->getStyle());
    }

    public function toBackupLine(): string
    {
        return BackupLineFormat::encode([
            'kind' => BackupSchema::KIND_LABEL,
            'name' => $this->name,
            'position' => $this->position,
            'color' => $this->style->color,
            'icon' => $this->style->icon,
        ]);
    }

    /**
     * @param array<string, mixed> $line
     */
    private static function requireName(array $line): string
    {
        $name = trim(LineField::string($line, 'name'));
        if ('' === $name || mb_strlen($name) > Label::NAME_MAX_LENGTH) {
            throw new InvalidBackupException(sprintf(
                'Field "name" of a label must hold 1 to %d characters.',
                Label::NAME_MAX_LENGTH,
            ));
        }

        return $name;
    }
}
