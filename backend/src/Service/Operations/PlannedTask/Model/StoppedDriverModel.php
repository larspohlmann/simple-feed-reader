<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask\Model;

use App\Enum\PlannedTaskDriver;

final readonly class StoppedDriverModel
{
    public function __construct(
        public PlannedTaskDriver $driver,
        public \DateTimeImmutable $since,
    ) {
    }
}
