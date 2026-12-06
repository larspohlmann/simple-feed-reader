<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

final readonly class TablePlan
{
    /** @param list<string> $usedKeyParts */
    public function __construct(
        public string $table,
        public string $accessType,
        public ?string $key,
        public array $usedKeyParts,
        public int $rowsExaminedPerScan,
        public bool $isMaterialized = false,
    ) {
    }

    /** The access path without the rows estimate, which drifts with the statistics while the path stays. */
    public function identity(): string
    {
        return sprintf(
            '%s %s %s(%s)',
            $this->table,
            $this->accessType,
            $this->key ?? '-',
            implode(',', $this->usedKeyParts),
        );
    }

    public static function fromBaselineLine(string $line): self
    {
        if (preg_match('/^(\S+) (\S+) (\S+)\(([^()]*)\) rows (\d+)$/', $line, $match) !== 1) {
            throw new \UnexpectedValueException('Not a baseline table line: ' . $line);
        }

        return new self(
            $match[1],
            $match[2],
            $match[3] === '-' ? null : $match[3],
            $match[4] === '' ? [] : explode(',', $match[4]),
            (int) $match[5],
        );
    }

    public function toBaselineLine(): string
    {
        return $this->identity() . ' rows ' . $this->rowsExaminedPerScan;
    }

    #[\NoDiscard]
    public function withRowsExaminedPerScan(int $rows): self
    {
        return clone($this, ['rowsExaminedPerScan' => $rows]);
    }
}
