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
}
