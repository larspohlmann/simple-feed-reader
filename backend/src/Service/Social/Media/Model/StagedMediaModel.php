<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Model;

final readonly class StagedMediaModel
{
    public function __construct(
        public string $id,
        public int $ownerId,
        public MediaType $type,
        public string $mimeType,
        public string $bytes,
        public int $width,
        public int $height,
        public bool $animated,
        public string $preview,
    ) {
    }
}
