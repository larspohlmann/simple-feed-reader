<?php

declare(strict_types=1);

namespace App\Tests\Performance\Scenario;

final readonly class CapturedStatement
{
    /**
     * @param list<mixed> $parameters
     * @param list<mixed> $types
     */
    public function __construct(
        public string $sql,
        public array $parameters,
        public array $types,
        public string $origin,
    ) {
    }
}
