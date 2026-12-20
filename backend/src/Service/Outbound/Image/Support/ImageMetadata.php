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

    private const int GIF_APPLICATION_ID_OFFSET = 3;
    private const int GIF_APPLICATION_ID_LENGTH = 11;
    private const string GIF_ANIMATION_LOOP = 'NETSCAPE2.0';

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
        if (!str_starts_with($bytes, 'GIF8')) {
            return null;
        }
        $blocks = GifBlocks::splitBlocks($bytes);
        $last = $blocks[\count($blocks) - 1];
        if (GifBlocks::TRAILER !== $last['kind'] || $last['end'] > \strlen($bytes)) {
            return null;
        }
        $kept = '';
        foreach ($blocks as $block) {
            if (!self::isGifMetadata($bytes, $block)) {
                $kept .= substr($bytes, $block['start'], $block['end'] - $block['start']);
            }
        }

        return $kept . substr($bytes, $last['end']);
    }

    /** @param array{kind: int, start: int, end: int} $block */
    private static function isGifMetadata(string $bytes, array $block): bool
    {
        if (GifBlocks::EXTENSION_INTRODUCER !== $block['kind']) {
            return false;
        }
        $label = \ord($bytes[$block['start'] + 1] ?? "\0");
        if (GifBlocks::COMMENT_LABEL === $label) {
            return true;
        }
        $idStart = $block['start'] + self::GIF_APPLICATION_ID_OFFSET;
        $applicationId = substr($bytes, $idStart, self::GIF_APPLICATION_ID_LENGTH);

        return GifBlocks::APPLICATION_LABEL === $label && self::GIF_ANIMATION_LOOP !== $applicationId;
    }

    private static function readBigEndian(string $bytes, int $position): int
    {
        return self::readUnsigned('N', $bytes, $position);
    }

    private static function readLittleEndian(string $bytes, int $position): int
    {
        return self::readUnsigned('V', $bytes, $position);
    }

    private static function readUnsigned(string $format, string $bytes, int $position): int
    {
        $unpacked = unpack($format, $bytes, $position);
        $value = \is_array($unpacked) ? $unpacked[1] ?? null : null;

        return \is_int($value) ? $value : 0;
    }
}
