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

    /** @return array{width: int, height: int}|null */
    public function dimensions(): ?array
    {
        return null === $this->width || null === $this->height
            ? null
            : ['width' => $this->width, 'height' => $this->height];
    }
}
