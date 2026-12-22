<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Model;

final readonly class VideoStorageLimitsModel
{
    public function __construct(
        public int $maxBytesPerUser = 1_000_000_000,
        public int $minFreeBytes = 1_000_000_000,
    ) {
    }
}
