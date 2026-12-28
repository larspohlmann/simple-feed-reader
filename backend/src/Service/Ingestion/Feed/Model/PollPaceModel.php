<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Feed\Model;

final readonly class PollPaceModel
{
    public function __construct(
        public int $floorMinutes,
        public int $ceilingMinutes,
    ) {
    }
}
