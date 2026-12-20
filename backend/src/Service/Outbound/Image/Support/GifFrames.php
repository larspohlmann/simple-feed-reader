<?php

declare(strict_types=1);

namespace App\Service\Outbound\Image\Support;

final class GifFrames
{
    private const int HEADER_LENGTH = 13;
    private const int EXTENSION_INTRODUCER = 0x21;
    private const int IMAGE_DESCRIPTOR = 0x2C;
    private const int SCREEN_FLAGS_OFFSET = 10;
    private const int EXTENSION_HEADER_LENGTH = 2;
    private const int DESCRIPTOR_FLAGS_OFFSET = 9;
    private const int DESCRIPTOR_LENGTH = 11;
    private const int COLOR_TABLE_PRESENT = 0x80;
    private const int COLOR_TABLE_SIZE_MASK = 0x07;
    private const int COLOR_TABLE_ENTRY_BYTES = 3;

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
        $position = self::HEADER_LENGTH + self::colorTableLength(ord($bytes[self::SCREEN_FLAGS_OFFSET] ?? "\0"));
        $frames = 0;

        while ($position < $length) {
            $block = ord($bytes[$position]);
            if ($block === self::EXTENSION_INTRODUCER) {
                $position = self::skipSubBlocks($bytes, $position + self::EXTENSION_HEADER_LENGTH);
            } elseif ($block === self::IMAGE_DESCRIPTOR) {
                $frames++;
                $flags = ord($bytes[$position + self::DESCRIPTOR_FLAGS_OFFSET] ?? "\0");
                $position = self::skipSubBlocks($bytes, $position + self::DESCRIPTOR_LENGTH + self::colorTableLength($flags));
            } else {
                break;
            }
        }

        return $frames;
    }

    private static function colorTableLength(int $flags): int
    {
        return ($flags & self::COLOR_TABLE_PRESENT) === 0
            ? 0
            : self::COLOR_TABLE_ENTRY_BYTES * (2 ** (($flags & self::COLOR_TABLE_SIZE_MASK) + 1));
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
