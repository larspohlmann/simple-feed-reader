<?php

declare(strict_types=1);

namespace App\Service\Social\Media\Support;

/** Names a video's type from its first 64 bytes. */
final class VideoMagicBytes
{
    private const array STILL_AND_AUDIO_BRANDS = [
        'heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'mif1', 'msf1', 'avif', 'avis', 'crx ',
        'M4A ', 'M4B ', 'M4P ',
    ];

    private const string EBML_SIGNATURE = "\x1A\x45\xDF\xA3";

    /** The DocType element with its size written in one byte or in eight. */
    private const string WEBM_DOCUMENT_TYPE = '/\x42\x82(?:\x84|\x01\x00{6}\x04)webm/';

    public static function detectType(string $firstBytes): ?string
    {
        if (str_starts_with($firstBytes, self::EBML_SIGNATURE)) {
            return preg_match(self::WEBM_DOCUMENT_TYPE, $firstBytes) === 1 ? 'video/webm' : null;
        }

        $brand = substr($firstBytes, 8, 4);
        if (substr($firstBytes, 4, 4) !== 'ftyp' || \strlen($brand) < 4) {
            return null;
        }
        if (\in_array($brand, self::STILL_AND_AUDIO_BRANDS, true)) {
            return null;
        }

        return $brand === 'qt  ' ? 'video/quicktime' : 'video/mp4';
    }

    private function __construct()
    {
    }
}
