<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

/** A label on an article. The date is null only in a file from before labels carried dates. */
final readonly class BackedUpLabel
{
    public function __construct(
        public string $name,
        public ?\DateTimeImmutable $labeledAt,
    ) {
    }
}
