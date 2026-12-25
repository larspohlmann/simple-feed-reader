<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Support;

/** An e-reader shows an error page for a whole chapter over one character XML 1.0 forbids. */
final class XmlText
{
    private const string FORBIDDEN = '/[^\t\n\r\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]+/u';

    public static function clean(string $text): string
    {
        return (string) preg_replace(self::FORBIDDEN, '', mb_scrub($text, 'UTF-8'));
    }

    private function __construct()
    {
    }
}
