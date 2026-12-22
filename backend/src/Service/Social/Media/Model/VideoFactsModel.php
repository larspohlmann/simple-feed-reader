<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Model;

/** What the sender's device says about a video; nothing here is read from the file. */
final readonly class VideoFactsModel
{
    public function __construct(
        public ?int $width,
        public ?int $height,
        public ?int $durationMs,
    ) {
    }
}
