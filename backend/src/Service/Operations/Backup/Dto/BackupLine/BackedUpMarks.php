<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\EntryMarks;

/**
 * The dates an article was favourited, kept and liked. The legacy flags only read a file from before
 * those marks carried dates; a file never writes them.
 */
final readonly class BackedUpMarks
{
    public function __construct(
        public ?\DateTimeImmutable $favoritedAt = null,
        public ?\DateTimeImmutable $keptAt = null,
        public ?\DateTimeImmutable $likedAt = null,
        public bool $legacyFavorite = false,
        public bool $legacyKept = false,
    ) {
    }

    public static function fromMarks(EntryMarks $marks): self
    {
        return new self($marks->favoritedAt, $marks->keptAt, $marks->likedAt);
    }

    public function toEntryMarks(\DateTimeImmutable $effectiveDate): EntryMarks
    {
        return new EntryMarks(
            $this->favoritedAt ?? ($this->legacyFavorite ? $effectiveDate : null),
            $this->keptAt ?? ($this->legacyKept ? $effectiveDate : null),
            $this->likedAt,
        );
    }
}
