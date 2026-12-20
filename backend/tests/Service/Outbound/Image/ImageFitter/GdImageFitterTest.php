<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Image\ImageFitter;

use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\ImageFitter\GdImageFitter;
use App\Service\Outbound\Image\Model\ImageCapsModel;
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

    public function testAnOpaquePngThatMustShrinkBecomesJpeg(): void
    {
        $image = imagecreatetruecolor(800, 800);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();

        $fitted = (new GdImageFitter())->fitWithin($bytes, new ImageCapsModel(PHP_INT_MAX, 10_000));

        self::assertSame('image/jpeg', $this->mimeOf($fitted));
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
