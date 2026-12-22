<?php

declare(strict_types=1);

namespace App\Tests\Support;

/** Builds the bytes of mp4/mov box trees. */
final class Mp4Files
{
    public static function box(string $type, string ...$contents): string
    {
        $content = implode('', $contents);

        return pack('N', 8 + \strlen($content)) . $type . $content;
    }

    public static function wideBox(string $type, string $content): string
    {
        return pack('N', 1) . $type . pack('J', 16 + \strlen($content)) . $content;
    }

    public static function movie(string ...$boxes): string
    {
        return self::box('ftyp', 'isom') . self::box('mdat', 'media') . self::box('moov', ...$boxes);
    }

    public static function handler(): string
    {
        return self::box('hdlr', str_repeat("\0", 8), 'mdta', str_repeat("\0", 13));
    }

    /** The `meta` of an mp4: a full box. */
    public static function fullMetadata(string ...$boxes): string
    {
        return self::box('meta', "\0\0\0\0", self::handler(), ...$boxes);
    }

    /** The `meta` of a QuickTime movie: a plain box. */
    public static function plainMetadata(string ...$boxes): string
    {
        return self::box('meta', self::handler(), ...$boxes);
    }

    public static function keys(string ...$names): string
    {
        $entries = array_map(static fn (string $name): string => self::box('mdta', $name), $names);

        return self::box('keys', "\0\0\0\0", pack('N', \count($names)), ...$entries);
    }

    /** `ilst` for text values, numbered from 1 in the order of their keys. */
    public static function items(string ...$values): string
    {
        $entries = [];
        foreach (array_values($values) as $position => $value) {
            $entries[] = self::box(pack('N', $position + 1), self::data($value));
        }

        return self::box('ilst', ...$entries);
    }

    public static function data(string $value): string
    {
        return self::box('data', pack('NN', 1, 0), $value);
    }

    public static function locationText(string $text, ?int $declaredLength = null): string
    {
        return self::box("\xA9xyz", pack('nn', $declaredLength ?? \strlen($text), 0x55C4), $text);
    }
}
