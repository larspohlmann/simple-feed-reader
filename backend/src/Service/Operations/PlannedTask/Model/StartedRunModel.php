<?php

declare(strict_types=1);

namespace App\Service\Operations\PlannedTask\Model;

final readonly class StartedRunModel
{
    public function __construct(
        public PlannedRunModel $run,
        public \DateTimeImmutable $startedAt,
    ) {
    }
}
