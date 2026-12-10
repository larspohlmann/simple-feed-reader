<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Pass;

use App\Service\Operations\Backup\BackupLineSerializer;
use App\Service\Operations\Backup\Dto\BackupLine\BackupHeader;
use App\Service\Operations\Backup\Dto\BackupLine\EntryLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryShareLine;
use App\Service\Operations\Backup\Dto\BackupLine\EntryStateLine;
use App\Service\Operations\Backup\Dto\BackupLine\FooterLine;
use App\Service\Operations\Backup\Model\BackupPartModel;
use App\Service\Operations\Backup\Model\BackupProvenanceModel;
use App\Service\Operations\Backup\Support\BackupSchema;

/**
 * Accumulates one entry part's lines until its byte or entry budget is hit, then drains them as the next numbered
 * part, between its header and footer, and resets for the part after.
 */
final class BackupPartBuffer
{
    public const int MAX_BYTES = 8_388_608;
    public const int MAX_ENTRIES = 2000;

    /** @var list<string> */
    private array $entryLines = [];

    /** @var list<string> */
    private array $entryStateLines = [];

    /** @var list<string> */
    private array $entryShareLines = [];

    private int $bytes = 0;
    private int $partsWritten = 0;

    public function __construct(
        private readonly BackupLineSerializer $lines,
        private readonly BackupProvenanceModel $provenance,
    ) {
    }

    public function add(EntryLine $entryLine, ?EntryStateLine $entryStateLine): void
    {
        $entryBytes = $this->lines->formatLine($entryLine);
        $this->entryLines[] = $entryBytes;
        $this->bytes += \strlen($entryBytes);

        if (null !== $entryStateLine) {
            $stateBytes = $this->lines->formatLine($entryStateLine);
            $this->entryStateLines[] = $stateBytes;
            $this->bytes += \strlen($stateBytes);
        }
    }

    public function addShare(EntryShareLine $entryShareLine): void
    {
        $shareBytes = $this->lines->formatLine($entryShareLine);
        $this->entryShareLines[] = $shareBytes;
        $this->bytes += \strlen($shareBytes);
    }

    public function isFull(): bool
    {
        return $this->entryCount() >= self::MAX_ENTRIES || $this->bytes >= self::MAX_BYTES;
    }

    public function isEmpty(): bool
    {
        return [] === $this->entryLines;
    }

    public function entryCount(): int
    {
        return \count($this->entryLines);
    }

    public function entryStateCount(): int
    {
        return \count($this->entryStateLines);
    }

    public function entryShareCount(): int
    {
        return \count($this->entryShareLines);
    }

    public function partsWritten(): int
    {
        return $this->partsWritten;
    }

    public function drainPart(): BackupPartModel
    {
        ++$this->partsWritten;
        $lines = [
            $this->lines->formatLine(BackupHeader::entryPart($this->provenance, $this->partsWritten)),
            ...$this->entryLines,
            ...$this->entryStateLines,
            ...$this->entryShareLines,
            $this->lines->formatLine($this->buildFooter()),
        ];
        $part = BackupPartModel::entries($this->partsWritten, BackupPartModel::gzip(implode("\n", $lines) . "\n"));
        $this->reset();

        return $part;
    }

    private function buildFooter(): FooterLine
    {
        return FooterLine::fromCounts([
            BackupSchema::KIND_ENTRY => $this->entryCount(),
            BackupSchema::KIND_ENTRY_STATE => $this->entryStateCount(),
            BackupSchema::KIND_ENTRY_SHARE => $this->entryShareCount(),
        ]);
    }

    private function reset(): void
    {
        $this->entryLines = [];
        $this->entryStateLines = [];
        $this->entryShareLines = [];
        $this->bytes = 0;
    }
}
