<?php

declare(strict_types=1);

namespace App\Service\Outbound\Image\Model;

final readonly class ImageCapsModel
{
    public function __construct(
        public int $maxBytes,
        public ?int $maxPixels,
    ) {
    }
}
