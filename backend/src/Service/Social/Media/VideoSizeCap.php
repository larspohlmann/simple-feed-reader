<?php

declare(strict_types=1);

namespace App\Service\Social\Media;

/** The largest video this install takes. */
final readonly class VideoSizeCap
{
    public const int IN_REQUEST_BYTES = 60_000_000;

    public function readMaxBytes(): int
    {
        return self::IN_REQUEST_BYTES;
    }
}
