<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto;

use App\Entity\Label;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Support\BackupLineFormat;
use App\Service\Operations\Backup\Support\BackupSchema;
use App\Service\Operations\Backup\Support\LineField;

/**
 * One of the account's labels, with its place in the reader's own order.
 */
final readonly class LabelLine
{
    public function __construct(
        public string $name,
        public int $position,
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
        );
    }

    public static function fromLabel(Label $label): self
    {
        return new self(name: $label->getName(), position: $label->getPosition());
    }

    public function toBackupLine(): string
    {
        return BackupLineFormat::encode([
            'kind' => BackupSchema::KIND_LABEL,
            'name' => $this->name,
            'position' => $this->position,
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
