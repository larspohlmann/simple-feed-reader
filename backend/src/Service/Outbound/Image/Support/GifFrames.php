<?php

declare(strict_types=1);

namespace App\Service\Outbound\Image\Support;

final class GifFrames
{
    private const int HEADER_LENGTH = 13;
    private const int EXTENSION_INTRODUCER = 0x21;
    private const int IMAGE_DESCRIPTOR = 0x2C;

    private function __construct()
    {
    }

    public static function isAnimated(string $bytes): bool
    {
        if (!str_starts_with($bytes, 'GIF8')) {
            return false;
        }

        return self::countFrames($bytes) > 1;
    }

    private static function countFrames(string $bytes): int
    {
        $length = strlen($bytes);
        $position = self::HEADER_LENGTH + self::colorTableLength(ord($bytes[10] ?? "\0"));
        $frames = 0;

        while ($position < $length) {
            $block = ord($bytes[$position]);
            if ($block === self::EXTENSION_INTRODUCER) {
                $position = self::skipSubBlocks($bytes, $position + 2);
            } elseif ($block === self::IMAGE_DESCRIPTOR) {
                $frames++;
                $flags = ord($bytes[$position + 9] ?? "\0");
                $position = self::skipSubBlocks($bytes, $position + 11 + self::colorTableLength($flags));
            } else {
                break;
            }
        }

        return $frames;
    }

    private static function colorTableLength(int $flags): int
    {
        return ($flags & 0x80) === 0 ? 0 : 3 * (2 ** (($flags & 0x07) + 1));
    }

    private static function skipSubBlocks(string $bytes, int $position): int
    {
        $length = strlen($bytes);
        while ($position < $length) {
            $size = ord($bytes[$position]);
            $position += $size + 1;
            if ($size === 0) {
                break;
            }
        }

        return $position;
    }
}
