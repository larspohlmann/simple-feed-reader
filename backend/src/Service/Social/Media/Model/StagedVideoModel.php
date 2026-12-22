<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Model;

final readonly class StagedVideoModel
{
    public function __construct(
        public string $id,
        public int $ownerId,
        public string $mimeType,
        public string $path,
        public VideoFactsModel $facts,
    ) {
    }
}
