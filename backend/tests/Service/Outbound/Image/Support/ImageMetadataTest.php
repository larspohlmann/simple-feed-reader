<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Image\Support;

use App\Service\Outbound\Image\Support\GifFrames;
use App\Service\Outbound\Image\Support\ImageMetadata;
use PHPUnit\Framework\TestCase;

final class ImageMetadataTest extends TestCase
{
    public function testAPngLosesItsExifAndTextChunks(): void
    {
        $plain = $this->pngBytes();
        $tagged = $this->injectPngChunks($plain, [
            $this->pngChunk('eXIf', 'GPS-SECRET'),
            $this->pngChunk('tEXt', "Comment\0hello"),
            $this->pngChunk('tIME', "\x07\xE9\x0C\x14\x00\x00\x00"),
        ]);

        $stripped = ImageMetadata::stripMetadata($tagged, 'image/png');

        self::assertSame($plain, $stripped);
        self::assertNotFalse(imagecreatefromstring($stripped));
        self::assertStringNotContainsString('eXIf', $stripped);
        self::assertStringNotContainsString('tEXt', $stripped);
    }

    public function testAWebpLosesExifAndXmpAndItsFlags(): void
    {
        $webp = $this->webpWithMetadata();

        $stripped = ImageMetadata::stripMetadata($webp, 'image/webp');

        self::assertStringNotContainsString('EXIF', $stripped);
        self::assertStringNotContainsString('XMP ', $stripped);
        self::assertSame(0, ord($stripped[20]) & 0x0C);
        self::assertSame(0x20, ord($stripped[20]) & 0x20);
        self::assertSame(\strlen($stripped) - 8, (int) hexdec(bin2hex(strrev(substr($stripped, 4, 4)))));
        self::assertNotFalse(imagecreatefromstring($stripped));
    }

    public function testAGifLosesCommentsButKeepsItsLoop(): void
    {
        $gif = $this->gifWithBlocks();

        $stripped = ImageMetadata::stripMetadata($gif, 'image/gif');

        self::assertStringNotContainsString('secret-comment', $stripped);
        self::assertStringNotContainsString('XMP DataXMP', $stripped);
        self::assertStringContainsString('NETSCAPE2.0', $stripped);
        self::assertTrue(GifFrames::isAnimated($stripped));
        self::assertSame(\strlen($gif) - $this->gifRemovedLength(), \strlen($stripped));
    }

    public function testMalformedBytesComeBackUnchanged(): void
    {
        $cutPng = substr($this->injectPngChunks($this->pngBytes(), [$this->pngChunk('tEXt', 'abc')]), 0, 45);
        $cutWebp = substr($this->webpWithMetadata(), 0, 40);
        $cutGif = substr($this->gifWithBlocks(), 0, 40);

        self::assertSame($cutPng, ImageMetadata::stripMetadata($cutPng, 'image/png'));
        self::assertSame($cutWebp, ImageMetadata::stripMetadata($cutWebp, 'image/webp'));
        self::assertSame($cutGif, ImageMetadata::stripMetadata($cutGif, 'image/gif'));
        self::assertSame('garbage', ImageMetadata::stripMetadata('garbage', 'image/png'));
        self::assertSame('garbage', ImageMetadata::stripMetadata('garbage', 'image/jpeg'));
    }

    public function testGarbageAfterAGifTrailerIsKeptWhileMetadataGoes(): void
    {
        $gif = $this->gifWithBlocks() . "\x21\xFE\x07garbage\x00";

        $stripped = ImageMetadata::stripMetadata($gif, 'image/gif');

        self::assertStringNotContainsString('secret-comment', $stripped);
        self::assertStringEndsWith(";\x21\xFE\x07garbage\x00", $stripped);
    }

    public function testImpossibleChunkSizesComeBackUnchanged(): void
    {
        $png = substr($this->pngBytes(), 0, 33) . "\xFF\xFF\xFF\xFFtEXtabc";
        $webp = $this->webpWithMetadata();
        $oversized = substr($webp, 0, 12) . 'EXIF' . pack('V', 1000) . 'abc';
        $unpadded = substr($webp, 0, 12) . 'EXIF' . pack('V', 3) . 'abc';

        self::assertSame($png, ImageMetadata::stripMetadata($png, 'image/png'));
        self::assertSame($oversized, ImageMetadata::stripMetadata($oversized, 'image/webp'));
        self::assertSame($unpadded, ImageMetadata::stripMetadata($unpadded, 'image/webp'));
    }

    private function pngBytes(): string
    {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function pngChunk(string $type, string $payload): string
    {
        return pack('N', \strlen($payload)) . $type . $payload . pack('N', crc32($type . $payload));
    }

    /** @param list<string> $chunks */
    private function injectPngChunks(string $png, array $chunks): string
    {
        return substr($png, 0, 33) . implode('', $chunks) . substr($png, 33);
    }

    private function webpWithMetadata(): string
    {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagewebp($image);
        $simple = (string) ob_get_clean();
        $bitstream = substr($simple, 12);
        $vp8x = 'VP8X' . pack('V', 10) . "\x2C\x00\x00\x00" . "\x03\x00\x00\x03\x00\x00";
        $exif = 'EXIF' . pack('V', 3) . "abc\0";
        $xmp = 'XMP ' . pack('V', 4) . 'abcd';
        $body = 'WEBP' . $vp8x . $bitstream . $exif . $xmp;

        return 'RIFF' . pack('V', \strlen($body)) . $body;
    }

    private function gifWithBlocks(): string
    {
        $header = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF";
        $loop = "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00";
        $comment = "\x21\xFE\x0Esecret-comment\x00";
        $xmp = "\x21\xFF\x0BXMP DataXMP\x04abcd\x00";
        $frame = "\x21\xF9\x04\x00\x0A\x00\x00\x00\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x01\x44\x00";

        return $header . $loop . $comment . $xmp . $frame . $frame . "\x3B";
    }

    private function gifRemovedLength(): int
    {
        return \strlen("\x21\xFE\x0Esecret-comment\x00") + \strlen("\x21\xFF\x0BXMP DataXMP\x04abcd\x00");
    }
}
