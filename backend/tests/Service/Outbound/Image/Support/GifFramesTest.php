<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Image\Support;

use App\Service\Outbound\Image\Support\GifFrames;
use PHPUnit\Framework\TestCase;

final class GifFramesTest extends TestCase
{
    public function testAOneFrameGifIsNotAnimatedAndATwoFrameGifIs(): void
    {
        self::assertFalse(GifFrames::isAnimated($this->gif(1)));
        self::assertTrue(GifFrames::isAnimated($this->gif(2)));
    }

    public function testBytesThatAreNoGifAreNotAnimated(): void
    {
        self::assertFalse(GifFrames::isAnimated('GIF89a'));
        self::assertFalse(GifFrames::isAnimated('plain text, not a gif at all'));
    }

    public function testAGifCutAfterItsFirstFrameIsNotAnimated(): void
    {
        $oneFrame = strlen($this->gif(1)) - 1;

        self::assertFalse(GifFrames::isAnimated(substr($this->gif(2), 0, $oneFrame)));
    }

    public function testAGifCutAfterTheSecondDescriptorIsAnimated(): void
    {
        $cut = strlen($this->gif(1)) - 1 + 8 + 10;

        self::assertTrue(GifFrames::isAnimated(substr($this->gif(2), 0, $cut)));
    }

    public function testRealLzwDataIsWalkedToTheRightFrameCount(): void
    {
        $single = $this->gdGif();
        $frameStart = 13 + 3 * 2 ** ((\ord($single[10]) & 7) + 1);
        $frame = substr($single, $frameStart, -1);
        $double = substr($single, 0, $frameStart) . $frame . $frame . ';';

        self::assertGreaterThan(255, strlen($frame));
        self::assertFalse(GifFrames::isAnimated($single));
        self::assertTrue(GifFrames::isAnimated($double));
    }

    private function gdGif(): string
    {
        mt_srand(7);
        $image = imagecreate(100, 100);
        $colors = [];
        for ($index = 0; $index < 64; $index++) {
            $color = imagecolorallocate($image, $index * 4, mt_rand(0, 255), mt_rand(0, 255));
            self::assertIsInt($color);
            $colors[] = $color;
        }
        for ($x = 0; $x < 100; $x++) {
            for ($y = 0; $y < 100; $y++) {
                imagesetpixel($image, $x, $y, $colors[mt_rand(0, 63)]);
            }
        }
        ob_start();
        imagegif($image);

        return (string) ob_get_clean();
    }

    private function gif(int $frames): string
    {
        $colorTable = "\x00\x00\x00\xFF\xFF\xFF";
        $bytes = "GIF89a\x01\x00\x01\x00\x80\x00\x00" . $colorTable;
        for ($frame = 0; $frame < $frames; $frame++) {
            $bytes .= "\x21\xF9\x04\x00\x0A\x00\x00\x00";
            $bytes .= "\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00";
            $bytes .= "\x02\x02\x44\x01\x00";
        }

        return $bytes . "\x3B";
    }
}
