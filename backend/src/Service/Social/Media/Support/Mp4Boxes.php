<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Support;

use App\Service\Social\Media\Exception\VideoUnreadableException;
use App\Service\Social\Media\Model\Mp4BoxModel;

/** Reads the box structure of an mp4/mov, seeking over what the boxes hold. */
final class Mp4Boxes
{
    private const int HEADER_LENGTH = 8;

    private const int WIDE_HEADER_LENGTH = 16;

    /** Bounds the list a crafted file of empty boxes would fill; fragmented recordings stay far below. */
    private const int MAXIMUM_BOXES = 100_000;

    /**
     * @param resource $file
     *
     * @return list<Mp4BoxModel>
     */
    public static function readBoxes(mixed $file, int $offset, int $length): array
    {
        $boxes = [];
        $end = $offset + $length;
        while ($end - $offset >= self::HEADER_LENGTH) {
            if (\count($boxes) === self::MAXIMUM_BOXES) {
                throw new VideoUnreadableException('The video has too many boxes.');
            }
            $box = self::readBox($file, $offset, $end - $offset);
            $boxes[] = $box;
            $offset = $box->contentOffset + $box->contentLength;
        }
        self::requireZeroPadding($file, $offset, $end - $offset);

        return $boxes;
    }

    /** @param resource $file */
    public static function readBytes(mixed $file, int $offset, int $length): string
    {
        if ($length === 0) {
            return '';
        }
        $bytes = $length > 0 && fseek($file, $offset) === 0 ? fread($file, $length) : false;
        if ($bytes === false || \strlen($bytes) !== $length) {
            throw new VideoUnreadableException('The video ends before its boxes do.');
        }

        return $bytes;
    }

    /** @param resource $file */
    public static function readNumber(mixed $file, int $offset, int $length): int
    {
        return (int) hexdec(bin2hex(self::readBytes($file, $offset, $length)));
    }

    /** @param resource $file */
    private static function readBox(mixed $file, int $offset, int $available): Mp4BoxModel
    {
        $size = self::readNumber($file, $offset, 4);
        $type = self::readBytes($file, $offset + 4, 4);
        $headerLength = self::HEADER_LENGTH;
        if ($size === 1) {
            $headerLength = self::WIDE_HEADER_LENGTH;
            $size = self::readWideSize($file, $offset + self::HEADER_LENGTH);
        } elseif ($size === 0) {
            $size = $available;
        }
        if ($size < $headerLength || $size > $available) {
            throw new VideoUnreadableException('A box of the video has an impossible size.');
        }

        return new Mp4BoxModel($type, $offset + $headerLength, $size - $headerLength);
    }

    /** @param resource $file */
    private static function readWideSize(mixed $file, int $offset): int
    {
        $high = self::readNumber($file, $offset, 4);
        if ($high > 0x7FFFFFFF) {
            throw new VideoUnreadableException('A box of the video has an impossible size.');
        }

        return ($high << 32) | self::readNumber($file, $offset + 4, 4);
    }

    /** @param resource $file */
    private static function requireZeroPadding(mixed $file, int $offset, int $length): void
    {
        if (trim(self::readBytes($file, $offset, $length), "\0") !== '') {
            throw new VideoUnreadableException('The video holds bytes that are no box.');
        }
    }

    private function __construct()
    {
    }
}
