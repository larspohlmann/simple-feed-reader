<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Model\BackupProvenanceModel;
use App\Service\Operations\Backup\Model\RestoreSourceModel;
use App\Service\Operations\Backup\Support\BackupSchema;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * A backup part's first line: format version, provenance, and where this
 * part sits among its siblings, so a restore can refuse a file it does not
 * understand before touching any data.
 */
final readonly class BackupHeader implements BackupLineInterface
{
    public function __construct(
        public int $schemaVersion,
        public \DateTimeImmutable $createdAt,
        public ?string $sourceUrl,
        public ?string $sourceEmail,
        public string $backupId,
        public int $part,
        public ?int $parts,
        public ?BackupTotals $totals,
    ) {
    }

    #[Ignore]
    public function isFoundation(): bool
    {
        return 0 === $this->part;
    }

    /**
     * @throws InvalidBackupException
     */
    public function requireCoherent(): self
    {
        if ($this->part < 0) {
            throw new InvalidBackupException(sprintf('Header part %d is negative.', $this->part));
        }

        if ($this->isFoundation()) {
            return $this->requireFoundationPartsAndTotals();
        }

        return $this->requireEntryPartDeclaresNeither();
    }

    public function toSource(): RestoreSourceModel
    {
        return new RestoreSourceModel(
            $this->backupId,
            $this->parts,
            $this->createdAt,
            $this->sourceUrl,
            $this->sourceEmail,
        );
    }

    private function requireFoundationPartsAndTotals(): self
    {
        if (null === $this->parts || $this->parts < 1 || null === $this->totals) {
            throw new InvalidBackupException('The foundation must declare its parts count and totals.');
        }

        return $this;
    }

    private function requireEntryPartDeclaresNeither(): self
    {
        if (null !== $this->parts || null !== $this->totals) {
            throw new InvalidBackupException(sprintf('Entry part %d must not declare parts or totals.', $this->part));
        }

        return $this;
    }

    public static function foundation(BackupProvenanceModel $provenance, int $parts, BackupTotals $totals): self
    {
        return self::stamped($provenance, 0, $parts, $totals);
    }

    public static function entryPart(BackupProvenanceModel $provenance, int $part): self
    {
        return self::stamped($provenance, $part, null, null);
    }

    private static function stamped(
        BackupProvenanceModel $provenance,
        int $part,
        ?int $parts,
        ?BackupTotals $totals,
    ): self {
        return new self(
            schemaVersion: BackupSchema::VERSION,
            createdAt: $provenance->createdAt,
            sourceUrl: $provenance->sourceUrl,
            sourceEmail: $provenance->sourceEmail,
            backupId: $provenance->backupId,
            part: $part,
            parts: $parts,
            totals: $totals,
        );
    }
}
