<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Model;

final readonly class Mp4BoxModel
{
    public function __construct(
        public string $type,
        public int $contentOffset,
        public int $contentLength,
    ) {
    }
}
