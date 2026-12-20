<?php

declare(strict_types=1);

namespace App\Service\Outbound\Image\Support;

/** Splits a GIF into its top-level blocks; a truncated tail ends the list with its last block cut at the end. */
final class GifBlocks
{
    public const int EXTENSION_INTRODUCER = 0x21;
    public const int IMAGE_DESCRIPTOR = 0x2C;
    public const int TRAILER = 0x3B;
    public const int COMMENT_LABEL = 0xFE;
    public const int APPLICATION_LABEL = 0xFF;
    public const int HEADER = 0;

    private const int HEADER_LENGTH = 13;
    private const int SCREEN_FLAGS_OFFSET = 10;
    private const int EXTENSION_HEADER_LENGTH = 2;
    private const int DESCRIPTOR_LENGTH = 10;
    private const int DESCRIPTOR_FLAGS_OFFSET = 9;
    private const int COLOR_TABLE_PRESENT = 0x80;
    private const int COLOR_TABLE_SIZE_MASK = 0x07;
    private const int COLOR_TABLE_ENTRY_BYTES = 3;

    private function __construct()
    {
    }

    /** @return list<array{kind: int, start: int, end: int}> the header first; the trailer or an unknown byte ends it; bytes after the trailer are not blocks */
    public static function splitBlocks(string $bytes): array
    {
        $length = \strlen($bytes);
        $screenFlags = \ord($bytes[self::SCREEN_FLAGS_OFFSET] ?? "\0");
        $position = min($length, self::HEADER_LENGTH + self::colorTableLength($screenFlags));
        $blocks = [['kind' => self::HEADER, 'start' => 0, 'end' => $position]];

        while ($position < $length) {
            $kind = \ord($bytes[$position]);
            $end = match ($kind) {
                self::EXTENSION_INTRODUCER => self::skipSubBlocks($bytes, $position + self::EXTENSION_HEADER_LENGTH),
                self::IMAGE_DESCRIPTOR => self::findImageEnd($bytes, $position),
                self::TRAILER => $position + 1,
                default => null,
            };
            if (null === $end) {
                break;
            }
            $end = min($end, $length);
            $blocks[] = ['kind' => $kind, 'start' => $position, 'end' => $end];
            if (self::TRAILER === $kind) {
                break;
            }
            $position = $end;
        }

        return $blocks;
    }

    private static function findImageEnd(string $bytes, int $position): int
    {
        $flags = \ord($bytes[$position + self::DESCRIPTOR_FLAGS_OFFSET] ?? "\0");
        $minimumCodeSizeOffset = $position + self::DESCRIPTOR_LENGTH + self::colorTableLength($flags);

        return self::skipSubBlocks($bytes, $minimumCodeSizeOffset + 1);
    }

    private static function skipSubBlocks(string $bytes, int $position): int
    {
        $length = \strlen($bytes);
        while ($position < $length) {
            $size = \ord($bytes[$position]);
            $position += $size + 1;
            if (0 === $size) {
                break;
            }
        }

        return $position;
    }

    private static function colorTableLength(int $flags): int
    {
        return ($flags & self::COLOR_TABLE_PRESENT) === 0
            ? 0
            : self::COLOR_TABLE_ENTRY_BYTES * (2 ** (($flags & self::COLOR_TABLE_SIZE_MASK) + 1));
    }
}
