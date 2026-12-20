<?php

declare(strict_types=1);

namespace App\Service\Outbound\Image\Support;

final class GifFrames
{
    private function __construct()
    {
    }

    public static function isAnimated(string $bytes): bool
    {
        if (!str_starts_with($bytes, 'GIF8')) {
            return false;
        }
        $frames = array_filter(
            GifBlocks::splitBlocks($bytes),
            static fn (array $block): bool => GifBlocks::IMAGE_DESCRIPTOR === $block['kind'],
        );

        return \count($frames) > 1;
    }
}
