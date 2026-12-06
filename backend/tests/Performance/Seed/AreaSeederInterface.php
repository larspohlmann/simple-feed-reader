<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

interface AreaSeederInterface
{
    public function seed(SeedContext $context): void;
}
