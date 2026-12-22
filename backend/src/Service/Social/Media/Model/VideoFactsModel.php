<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Model;

final readonly class VideoFactsModel
{
    public function __construct(
        public int $sizeBytes,
        public ?int $width,
        public ?int $height,
        public ?int $durationMs,
    ) {
    }
}
