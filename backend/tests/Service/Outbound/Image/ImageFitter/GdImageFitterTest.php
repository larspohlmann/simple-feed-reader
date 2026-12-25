<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Image\ImageFitter;

use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\ImageFitter\GdImageFitter;
use App\Service\Outbound\Image\Model\ImageCapsModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GdImageFitterTest extends TestCase
{
    public function testANormalizedJpegCarriesNoExifAndIsUpright(): void
    {
        $bytes = (string) file_get_contents(__DIR__ . '/../../../../Fixtures/Image/orientation-6-with-gps.jpg');

        $normalized = (new GdImageFitter())->normalizeJpeg($bytes);

        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($normalized));
        self::assertArrayNotHasKey('GPSLatitude', is_array($exif) ? $exif : []);
        self::assertSame(1, is_array($exif) ? ($exif['Orientation'] ?? 1) : 1);
        self::assertSame([20, 40], $this->dimensionsOf($normalized));
        $upright = imagecreatefromstring($normalized);
        self::assertNotFalse($upright);
        self::assertGreaterThan(150, imagecolorat($upright, 10, 35) >> 16 & 0xFF);
        self::assertGreaterThan(150, imagecolorat($upright, 10, 5) & 0xFF);
    }

    /**
     * @param array{int, int} $expectedSize
     * @param array{string, string, string, string} $expectedCorners top-left, top-right, bottom-left, bottom-right
     */
    #[DataProvider('orientations')]
    public function testEveryExifOrientationEndsUpright(
        int $orientation,
        array $expectedSize,
        array $expectedCorners,
    ): void {
        $normalized = (new GdImageFitter())->normalizeJpeg($this->quadrantJpeg($orientation));

        self::assertSame($expectedSize, $this->dimensionsOf($normalized));
        self::assertSame($expectedCorners, $this->cornersOf($normalized));
    }

    /** @return iterable<string, array{int, array{int, int}, array{string, string, string, string}}> */
    public static function orientations(): iterable
    {
        yield 'upright' => [1, [32, 16], ['red', 'green', 'blue', 'yellow']];
        yield 'mirrored horizontally' => [2, [32, 16], ['green', 'red', 'yellow', 'blue']];
        yield 'turned 180' => [3, [32, 16], ['yellow', 'blue', 'green', 'red']];
        yield 'mirrored vertically' => [4, [32, 16], ['blue', 'yellow', 'red', 'green']];
        yield 'transposed' => [5, [16, 32], ['red', 'blue', 'green', 'yellow']];
        yield 'turned 90 clockwise' => [6, [16, 32], ['blue', 'red', 'yellow', 'green']];
        yield 'transversed' => [7, [16, 32], ['yellow', 'green', 'blue', 'red']];
        yield 'turned 90 counter-clockwise' => [8, [16, 32], ['green', 'yellow', 'red', 'blue']];
    }

    public function testNormalizingBytesThatAreNoImageThrows(): void
    {
        $this->expectException(ImageProcessingException::class);

        (new GdImageFitter())->normalizeJpeg('not an image');
    }

    public function testAnImageWithinItsCapsComesBackUnchanged(): void
    {
        $bytes = $this->noisyJpeg(300, 200);

        self::assertSame($bytes, (new GdImageFitter())->fitWithin($bytes, new ImageCapsModel(strlen($bytes), null)));
    }

    public function testAnOversizedPhotoShrinksUnderTheByteCap(): void
    {
        $bytes = $this->noisyJpeg(3000, 2000);
        self::assertGreaterThan(2_000_000, strlen($bytes));

        $fitted = (new GdImageFitter())->fitWithin($bytes, new ImageCapsModel(2_000_000, null));

        self::assertLessThanOrEqual(2_000_000, strlen($fitted));
        self::assertNotFalse(imagecreatefromstring($fitted));
    }

    public function testThePixelCapScalesBeforeTheByteCap(): void
    {
        $bytes = $this->noisyJpeg(2000, 1000);

        $fitted = (new GdImageFitter())->fitWithin($bytes, new ImageCapsModel(PHP_INT_MAX, 1_000_000));

        [$width, $height] = $this->dimensionsOf($fitted);
        self::assertLessThanOrEqual(1_000_000, $width * $height);
        self::assertGreaterThan(900_000, $width * $height);
    }

    public function testAPngWithAlphaStaysPngWhenItShrinks(): void
    {
        $bytes = $this->alphaPng(1200, 1200);

        $fitted = (new GdImageFitter())->fitWithin($bytes, new ImageCapsModel(PHP_INT_MAX, 160_000));

        self::assertSame('image/png', $this->mimeOf($fitted));
        [$width, $height] = $this->dimensionsOf($fitted);
        self::assertLessThanOrEqual(160_000, $width * $height);
    }

    public function testATransparentPalettePngStaysPngWithTransparency(): void
    {
        $palette = imagecreate(600, 600);
        $transparent = (int) imagecolorallocate($palette, 0, 0, 0);
        imagecolortransparent($palette, $transparent);
        imagefilledrectangle($palette, 300, 0, 599, 599, (int) imagecolorallocate($palette, 200, 30, 30));
        ob_start();
        imagepng($palette);
        $bytes = (string) ob_get_clean();

        $fitted = (new GdImageFitter())->fitWithin($bytes, new ImageCapsModel(PHP_INT_MAX, 90_000));

        self::assertSame('image/png', $this->mimeOf($fitted));
        $decoded = imagecreatefromstring($fitted);
        self::assertNotFalse($decoded);
        self::assertSame(127, imagecolorat($decoded, 2, 2) >> 24 & 0x7F);
    }

    public function testAnOpaquePngThatMustShrinkBecomesJpeg(): void
    {
        $image = imagecreatetruecolor(800, 800);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();

        $fitted = (new GdImageFitter())->fitWithin($bytes, new ImageCapsModel(PHP_INT_MAX, 10_000));

        self::assertSame('image/jpeg', $this->mimeOf($fitted));
    }

    public function testAnOpaquePngThatFitsAsAJpegKeepsItsDimensions(): void
    {
        $bytes = $this->grainyGradientPng();
        self::assertGreaterThan(400_000, strlen($bytes));

        $fitted = (new GdImageFitter())->fitWithin($bytes, new ImageCapsModel(200_000, null));

        self::assertSame('image/jpeg', $this->mimeOf($fitted));
        self::assertSame([800, 800], $this->dimensionsOf($fitted));
    }

    public function testAnOversizedJpegIsScaledTowardTheByteCapBeforeEncoding(): void
    {
        $bytes = $this->noisyJpeg(3000, 2000);

        $fitted = (new GdImageFitter())->fitWithin($bytes, new ImageCapsModel(2_000_000, null));

        [$width] = $this->dimensionsOf($fitted);
        self::assertLessThanOrEqual(2_000_000, strlen($fitted));
        self::assertNotContains($width, [3000, 1500, 750, 375], 'a width on the halving rungs means no pre-scale ran');
    }

    public function testAnImpossibleByteCapThrows(): void
    {
        $this->expectException(ImageProcessingException::class);

        (new GdImageFitter())->fitWithin($this->noisyJpeg(400, 400), new ImageCapsModel(10, null));
    }

    public function testAPreviewIsAtMostTheGivenWidth(): void
    {
        $preview = (new GdImageFitter())->buildPreview($this->noisyJpeg(800, 400), 200);

        self::assertLessThanOrEqual(200, $this->dimensionsOf($preview)[0]);
        self::assertSame('image/jpeg', $this->mimeOf($preview));
    }

    public function testAPreviewOfASmallImageIsNotUpscaled(): void
    {
        $preview = (new GdImageFitter())->buildPreview($this->noisyJpeg(80, 40), 200);

        self::assertSame([80, 40], $this->dimensionsOf($preview));
    }

    public function testAPreviewOfARotatedPhotoIsUpright(): void
    {
        $preview = (new GdImageFitter())->buildPreview($this->quadrantJpeg(6), 200);

        self::assertSame([16, 32], $this->dimensionsOf($preview));
        self::assertSame(['blue', 'red', 'yellow', 'green'], $this->cornersOf($preview));
    }

    public function testThePreviewWidthLimitsTheUprightImage(): void
    {
        $preview = (new GdImageFitter())->buildPreview($this->quadrantJpeg(6, 80, 400), 200);

        self::assertSame([200, 40], $this->dimensionsOf($preview));
        self::assertSame(['blue', 'red', 'yellow', 'green'], $this->cornersOf($preview));
    }

    public function testAPreviewOfAPngKeepsItsOrientation(): void
    {
        ob_start();
        imagepng($this->quadrantImage(32, 16));

        $preview = (new GdImageFitter())->buildPreview((string) ob_get_clean(), 200);

        self::assertSame([32, 16], $this->dimensionsOf($preview));
        self::assertSame(['red', 'green', 'blue', 'yellow'], $this->cornersOf($preview));
    }

    public function testReadDimensionsDoesNotDecode(): void
    {
        $header = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 100000, 100000) . "\x08\x06\x00\x00\x00";

        $dimensions = (new GdImageFitter())->readDimensions($header . pack('N', 0) . 'IEND');

        self::assertSame([100000, 100000], [$dimensions->width, $dimensions->height]);
    }

    public function testReadDimensionsRejectsAnUnreadableHeader(): void
    {
        $this->expectException(ImageProcessingException::class);

        (new GdImageFitter())->readDimensions('garbage');
    }

    /** @return array{int, int} */
    private function dimensionsOf(string $bytes): array
    {
        $size = getimagesizefromstring($bytes);
        self::assertNotFalse($size);

        return [$size[0], $size[1]];
    }

    private function mimeOf(string $bytes): string
    {
        $size = getimagesizefromstring($bytes);
        self::assertNotFalse($size);

        return $size['mime'];
    }

    /**
     * @param positive-int $width
     * @param positive-int $height
     */
    private function quadrantImage(int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        $middle = intdiv($width, 2);
        $center = intdiv($height, 2);
        imagefilledrectangle($image, 0, 0, $middle - 1, $center - 1, 0xFF0000);
        imagefilledrectangle($image, $middle, 0, $width - 1, $center - 1, 0x00FF00);
        imagefilledrectangle($image, 0, $center, $middle - 1, $height - 1, 0x0000FF);
        imagefilledrectangle($image, $middle, $center, $width - 1, $height - 1, 0xFFFF00);

        return $image;
    }

    /**
     * @param positive-int $width
     * @param positive-int $height
     */
    private function quadrantJpeg(int $orientation, int $width = 32, int $height = 16): string
    {
        ob_start();
        imagejpeg($this->quadrantImage($width, $height), null, 95);
        $jpeg = (string) ob_get_clean();

        $tiff = "MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01"
            . pack('n', $orientation) . "\x00\x00\x00\x00\x00\x00";
        $app1 = "Exif\x00\x00" . $tiff;

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpeg, 2);
    }

    /** @return array{string, string, string, string} */
    private function cornersOf(string $bytes): array
    {
        $image = imagecreatefromstring($bytes);
        self::assertNotFalse($image);
        $width = imagesx($image);
        $height = imagesy($image);
        $name = static function (int $x, int $y) use ($image): string {
            $color = imagecolorat($image, $x, $y);
            $red = $color >> 16 & 0xFF;
            $green = $color >> 8 & 0xFF;
            $blue = $color & 0xFF;

            return match (true) {
                $red > 150 && $green > 150 && $blue < 100 => 'yellow',
                $red > 150 && $green < 100 => 'red',
                $green > 150 && $red < 100 => 'green',
                $blue > 150 => 'blue',
                default => 'unknown',
            };
        };

        return [
            $name(3, 3),
            $name($width - 4, 3),
            $name(3, $height - 4),
            $name($width - 4, $height - 4),
        ];
    }

    private function grainyGradientPng(): string
    {
        $image = imagecreatetruecolor(800, 800);
        mt_srand(7);
        for ($row = 0; $row < 800; $row++) {
            for ($column = 0; $column < 800; $column++) {
                $grain = mt_rand(0, 6);
                $red = intdiv($column, 4) + $grain;
                $green = intdiv($row, 4) + $grain;
                imagesetpixel($image, $column, $row, ($red << 16) | ($green << 8) | (100 + $grain));
            }
        }
        mt_srand();
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function noisyJpeg(int $width, int $height): string
    {
        if ($width < 1 || $height < 1) {
            self::fail('Test image dimensions must be positive.');
        }

        $image = imagecreatetruecolor($width, $height);
        mt_srand(7);
        for ($row = 0; $row < $height; $row++) {
            for ($column = 0; $column < $width; $column += 2) {
                $color = (mt_rand(0, 255) << 16) | (mt_rand(0, 255) << 8) | mt_rand(0, 255);
                imagesetpixel($image, $column, $row, $color);
                imagesetpixel($image, $column + 1, $row, $color);
            }
        }
        mt_srand();
        ob_start();
        imagejpeg($image, null, 95);

        return (string) ob_get_clean();
    }

    private function alphaPng(int $width, int $height): string
    {
        if ($width < 1 || $height < 1) {
            self::fail('Test image dimensions must be positive.');
        }

        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 10, 20, 30, 64));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
