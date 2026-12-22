<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Media\Support;

use App\Service\Social\Media\Support\VideoMagicBytes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VideoMagicBytesTest extends TestCase
{
    #[DataProvider('files')]
    public function testTheTypeComesFromTheFirstBytes(string $firstBytes, ?string $type): void
    {
        self::assertSame($type, VideoMagicBytes::detectType($firstBytes));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function files(): iterable
    {
        yield 'mp4' => [self::brand('isom'), 'video/mp4'];
        yield 'another mp4 brand' => [self::brand('mp42'), 'video/mp4'];
        yield 'quicktime' => [self::brand('qt  '), 'video/quicktime'];
        yield 'webm' => [self::matroska('webm'), 'video/webm'];
        yield 'matroska' => [self::matroska('matroska'), null];
        yield 'matroska with a stray webm' => [self::matroska('matroska') . 'webm', null];
        yield 'webm with an eight byte size' => ["\x1A\x45\xDF\xA3\x42\x82\x01\0\0\0\0\0\0\x04webm", 'video/webm'];
        $refused = [
            'heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'mif1', 'msf1', 'avif', 'avis', 'crx ',
            'M4A ', 'M4B ', 'M4P ',
        ];
        foreach ($refused as $brand) {
            yield $brand => [self::brand($brand), null];
        }
        yield 'png' => ["\x89PNG\r\n\x1A\n", null];
        yield 'a brand cut off' => ["\0\0\0\x20ftyp", null];
        yield 'nothing' => ['', null];
    }

    private static function brand(string $brand): string
    {
        return "\0\0\0\x20ftyp" . $brand . "\0\0\x02\0";
    }

    private static function matroska(string $documentType): string
    {
        $header = "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01";

        return $header . "\x42\x82" . pack('C', 0x80 | \strlen($documentType)) . $documentType;
    }
}
