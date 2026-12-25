<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

final readonly class SourceCoverage
{
    /**
     * @param array<string, string> $methods     line range by covered method
     * @param array<string, string> $linesByTest covered line ranges by test file
     */
    public function __construct(public string $sourceHash, public array $methods, public array $linesByTest)
    {
    }
}
