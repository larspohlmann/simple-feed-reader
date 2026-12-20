<?php

declare(strict_types=1);

namespace App\Service\Outbound\Image\Support;

/** Drops the metadata an image carries (EXIF, XMP, text, comments) and keeps its pixels byte-for-byte. */
final class ImageMetadata
{
    private const int PNG_SIGNATURE_LENGTH = 8;
    private const int PNG_CHUNK_OVERHEAD = 12;
    private const int PNG_CHUNK_HEADER_LENGTH = 8;
    private const string PNG_END = 'IEND';
    private const array PNG_METADATA_CHUNKS = ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME'];

    private const int RIFF_HEADER_LENGTH = 12;
    private const int RIFF_CHUNK_HEADER_LENGTH = 8;
    private const string WEBP_EXTENDED = 'VP8X';
    private const array WEBP_METADATA_CHUNKS = ['EXIF', 'XMP '];
    private const int WEBP_FLAGS_OFFSET = 8;
    private const int WEBP_METADATA_FLAGS = 0x0C;

    private const int GIF_HEADER_LENGTH = 13;
    private const int GIF_SCREEN_FLAGS_OFFSET = 10;
    private const int GIF_EXTENSION_INTRODUCER = 0x21;
    private const int GIF_COMMENT_LABEL = 0xFE;
    private const int GIF_APPLICATION_LABEL = 0xFF;
    private const int GIF_IMAGE_DESCRIPTOR = 0x2C;
    private const int GIF_TRAILER = 0x3B;
    private const int GIF_EXTENSION_HEADER_LENGTH = 2;
    private const int GIF_DESCRIPTOR_LENGTH = 10;
    private const int GIF_DESCRIPTOR_FLAGS_OFFSET = 9;
    private const int GIF_APPLICATION_ID_OFFSET = 3;
    private const int GIF_APPLICATION_ID_LENGTH = 11;
    private const string GIF_ANIMATION_LOOP = 'NETSCAPE2.0';
    private const int GIF_COLOR_TABLE_PRESENT = 0x80;
    private const int GIF_COLOR_TABLE_SIZE_MASK = 0x07;
    private const int GIF_COLOR_TABLE_ENTRY_BYTES = 3;

    private function __construct()
    {
    }

    public static function stripMetadata(string $bytes, string $mimeType): string
    {
        $stripped = match ($mimeType) {
            'image/png' => self::stripPng($bytes),
            'image/webp' => self::stripWebp($bytes),
            'image/gif' => self::stripGif($bytes),
            default => null,
        };

        return $stripped ?? $bytes;
    }

    private static function stripPng(string $bytes): ?string
    {
        if (!str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return null;
        }
        $length = \strlen($bytes);
        $kept = substr($bytes, 0, self::PNG_SIGNATURE_LENGTH);
        $position = self::PNG_SIGNATURE_LENGTH;

        while ($position + self::PNG_CHUNK_HEADER_LENGTH <= $length) {
            $payloadLength = self::readBigEndian($bytes, $position);
            $type = substr($bytes, $position + 4, 4);
            $end = $position + self::PNG_CHUNK_OVERHEAD + $payloadLength;
            if ($end > $length) {
                return null;
            }
            if (!\in_array($type, self::PNG_METADATA_CHUNKS, true)) {
                $kept .= substr($bytes, $position, $end - $position);
            }
            $position = $end;
            if (self::PNG_END === $type) {
                return $kept . substr($bytes, $position);
            }
        }

        return null;
    }

    private static function stripWebp(string $bytes): ?string
    {
        if (!str_starts_with($bytes, 'RIFF') || 'WEBP' !== substr($bytes, 8, 4)) {
            return null;
        }
        $length = \strlen($bytes);
        $body = '';
        $position = self::RIFF_HEADER_LENGTH;

        while ($position + self::RIFF_CHUNK_HEADER_LENGTH <= $length) {
            $type = substr($bytes, $position, 4);
            $payloadLength = self::readLittleEndian($bytes, $position + 4);
            $end = $position + self::RIFF_CHUNK_HEADER_LENGTH + $payloadLength + ($payloadLength & 1);
            if ($end > $length) {
                return null;
            }
            $chunk = substr($bytes, $position, $end - $position);
            if (self::WEBP_EXTENDED === $type) {
                $chunk = self::clearWebpMetadataFlags($chunk);
            }
            if (!\in_array($type, self::WEBP_METADATA_CHUNKS, true)) {
                $body .= $chunk;
            }
            $position = $end;
        }

        return $position === $length ? self::buildRiff($body) : null;
    }

    private static function clearWebpMetadataFlags(string $chunk): string
    {
        if (\strlen($chunk) <= self::WEBP_FLAGS_OFFSET) {
            return $chunk;
        }
        $chunk[self::WEBP_FLAGS_OFFSET] = \chr(\ord($chunk[self::WEBP_FLAGS_OFFSET]) & ~self::WEBP_METADATA_FLAGS);

        return $chunk;
    }

    private static function buildRiff(string $body): string
    {
        $content = 'WEBP' . $body;

        return 'RIFF' . pack('V', \strlen($content)) . $content;
    }

    private static function stripGif(string $bytes): ?string
    {
        if (!str_starts_with($bytes, 'GIF8') || \strlen($bytes) < self::GIF_HEADER_LENGTH) {
            return null;
        }
        $position = self::GIF_HEADER_LENGTH + self::colorTableLength(\ord($bytes[self::GIF_SCREEN_FLAGS_OFFSET]));
        $kept = substr($bytes, 0, $position);
        $length = \strlen($bytes);

        while ($position < $length) {
            $block = \ord($bytes[$position]);
            if (self::GIF_TRAILER === $block) {
                return $kept . substr($bytes, $position);
            }
            $end = match ($block) {
                self::GIF_EXTENSION_INTRODUCER => self::skipSubBlocks(
                    $bytes,
                    $position + self::GIF_EXTENSION_HEADER_LENGTH,
                ),
                self::GIF_IMAGE_DESCRIPTOR => self::findImageEnd($bytes, $position),
                default => null,
            };
            if (null === $end) {
                return null;
            }
            if (!self::isGifMetadata($bytes, $position)) {
                $kept .= substr($bytes, $position, $end - $position);
            }
            $position = $end;
        }

        return null;
    }

    private static function isGifMetadata(string $bytes, int $position): bool
    {
        if (self::GIF_EXTENSION_INTRODUCER !== \ord($bytes[$position])) {
            return false;
        }
        $label = \ord($bytes[$position + 1] ?? "\0");
        if (self::GIF_COMMENT_LABEL === $label) {
            return true;
        }

        $applicationId = substr($bytes, $position + self::GIF_APPLICATION_ID_OFFSET, self::GIF_APPLICATION_ID_LENGTH);

        return self::GIF_APPLICATION_LABEL === $label && self::GIF_ANIMATION_LOOP !== $applicationId;
    }

    private static function findImageEnd(string $bytes, int $position): ?int
    {
        if (!isset($bytes[$position + self::GIF_DESCRIPTOR_FLAGS_OFFSET])) {
            return null;
        }
        $flags = \ord($bytes[$position + self::GIF_DESCRIPTOR_FLAGS_OFFSET]);
        $dataStart = $position + self::GIF_DESCRIPTOR_LENGTH + self::colorTableLength($flags);

        return self::skipSubBlocks($bytes, $dataStart + 1);
    }

    private static function skipSubBlocks(string $bytes, int $position): ?int
    {
        $length = \strlen($bytes);
        while ($position < $length) {
            $size = \ord($bytes[$position]);
            $position += $size + 1;
            if (0 === $size) {
                return $position <= $length ? $position : null;
            }
        }

        return null;
    }

    private static function colorTableLength(int $flags): int
    {
        return ($flags & self::GIF_COLOR_TABLE_PRESENT) === 0
            ? 0
            : self::GIF_COLOR_TABLE_ENTRY_BYTES * (2 ** (($flags & self::GIF_COLOR_TABLE_SIZE_MASK) + 1));
    }

    private static function readBigEndian(string $bytes, int $position): int
    {
        return (int) hexdec(bin2hex(substr($bytes, $position, 4)));
    }

    private static function readLittleEndian(string $bytes, int $position): int
    {
        return (int) hexdec(bin2hex(strrev(substr($bytes, $position, 4))));
    }
}
