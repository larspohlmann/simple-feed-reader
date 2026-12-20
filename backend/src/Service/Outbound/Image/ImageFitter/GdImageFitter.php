<?php

declare(strict_types=1);

namespace App\Service\Outbound\Image\ImageFitter;

use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\Model\ImageCapsModel;
use App\Service\Outbound\Image\Model\ImageDimensionsModel;

final readonly class GdImageFitter implements ImageFitterInterface
{
    private const int NORMALIZED_QUALITY = 90;
    private const int PREVIEW_QUALITY = 75;
    private const int MIN_EDGE = 16;

    /** @var list<int> */
    private const array QUALITY_STEPS = [85, 75, 65, 55];

    public function __construct(private int $maxSourcePixels = 25_000_000)
    {
    }

    public function normalizeJpeg(string $bytes): string
    {
        $image = $this->decode($bytes);

        return $this->encodeJpeg($this->orient($image, $this->readOrientation($bytes)), self::NORMALIZED_QUALITY);
    }

    public function fitWithin(string $bytes, ImageCapsModel $caps): string
    {
        $dimensions = $this->readDimensions($bytes);
        if (strlen($bytes) <= $caps->maxBytes && !$this->exceedsPixels($dimensions, $caps)) {
            return $bytes;
        }

        $image = $this->scaleToPixelCap($this->decode($bytes), $caps);
        $keepsAlpha = $this->hasAlpha($image);

        while ($this->longestEdge($image) >= self::MIN_EDGE) {
            $fitted = $keepsAlpha ? $this->encodePng($image) : $this->findFittingJpeg($image, $caps->maxBytes);
            if ($fitted !== null && strlen($fitted) <= $caps->maxBytes) {
                return $fitted;
            }
            $image = $this->halve($image);
        }

        throw new ImageProcessingException('The image cannot be shrunk under the byte cap.');
    }

    public function buildPreview(string $bytes, int $maxWidth): string
    {
        $image = $this->decode($bytes);
        if (imagesx($image) > $maxWidth) {
            $image = $this->resize($image, $maxWidth, max(1, intdiv(imagesy($image) * $maxWidth, imagesx($image))));
        }

        return $this->encodeJpeg($image, self::PREVIEW_QUALITY);
    }

    public function readDimensions(string $bytes): ImageDimensionsModel
    {
        $dimensions = ImageDimensionsModel::fromBytes($bytes);
        if ($dimensions === null) {
            throw new ImageProcessingException('The image header is unreadable.');
        }

        return $dimensions;
    }

    private function exceedsPixels(ImageDimensionsModel $dimensions, ImageCapsModel $caps): bool
    {
        return $caps->maxPixels !== null && $dimensions->width * $dimensions->height > $caps->maxPixels;
    }

    private function decode(string $bytes): \GdImage
    {
        $dimensions = $this->readDimensions($bytes);
        if ($dimensions->width * $dimensions->height > $this->maxSourcePixels) {
            throw new ImageProcessingException('Source image exceeds the pixel cap.');
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new ImageProcessingException('GD could not decode the source image.');
        }

        return $image;
    }

    private function readOrientation(string $bytes): int
    {
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes));

        return is_array($exif) && is_int($exif['Orientation'] ?? null) ? $exif['Orientation'] : 1;
    }

    private function orient(\GdImage $image, int $orientation): \GdImage
    {
        $flipped = match ($orientation) {
            2, 4, 5, 7 => $this->flip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL),
            default => $image,
        };

        return match ($orientation) {
            3, 4 => $this->rotate($flipped, 180),
            6, 7 => $this->rotate($flipped, 90),
            5, 8 => $this->rotate($flipped, -90),
            default => $flipped,
        };
    }

    private function flip(\GdImage $image, int $mode): \GdImage
    {
        imageflip($image, $mode);

        return $image;
    }

    private function rotate(\GdImage $image, int $degrees): \GdImage
    {
        $rotated = imagerotate($image, -$degrees, 0);
        if ($rotated === false) {
            throw new ImageProcessingException('GD could not rotate the image.');
        }

        return $rotated;
    }

    private function scaleToPixelCap(\GdImage $image, ImageCapsModel $caps): \GdImage
    {
        $pixels = imagesx($image) * imagesy($image);
        if ($caps->maxPixels === null || $pixels <= $caps->maxPixels) {
            return $image;
        }

        $factor = sqrt($caps->maxPixels / $pixels);

        return $this->resize(
            $image,
            max(1, (int) floor(imagesx($image) * $factor)),
            max(1, (int) floor(imagesy($image) * $factor)),
        );
    }

    private function halve(\GdImage $image): \GdImage
    {
        return $this->resize($image, max(1, intdiv(imagesx($image), 2)), max(1, intdiv(imagesy($image), 2)));
    }

    private function resize(\GdImage $image, int $width, int $height): \GdImage
    {
        if ($width < 1 || $height < 1) {
            throw new ImageProcessingException('Target dimensions must be positive.');
        }

        $canvas = imagecreatetruecolor($width, $height);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $canvas;
    }

    private function longestEdge(\GdImage $image): int
    {
        return max(imagesx($image), imagesy($image));
    }

    private function hasAlpha(\GdImage $image): bool
    {
        $width = imagesx($image);
        $height = imagesy($image);
        for ($row = 0; $row < $height; $row++) {
            for ($column = 0; $column < $width; $column++) {
                if ((imagecolorat($image, $column, $row) >> 24) & 0x7F) {
                    return true;
                }
            }
        }

        return false;
    }

    private function findFittingJpeg(\GdImage $image, int $maxBytes): ?string
    {
        foreach (self::QUALITY_STEPS as $quality) {
            $encoded = $this->encodeJpeg($image, $quality);
            if (strlen($encoded) <= $maxBytes) {
                return $encoded;
            }
        }

        return null;
    }

    private function encodeJpeg(\GdImage $image, int $quality): string
    {
        $flat = $this->flatten($image);

        return $this->capture(static fn (\GdImage $canvas): bool => imagejpeg($canvas, null, $quality), $flat);
    }

    private function encodePng(\GdImage $image): string
    {
        imagesavealpha($image, true);

        return $this->capture(static fn (\GdImage $source): bool => imagepng($source, null, 9), $image);
    }

    private function flatten(\GdImage $image): \GdImage
    {
        $canvas = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        return $canvas;
    }

    /** @param callable(\GdImage): bool $encode */
    private function capture(callable $encode, \GdImage $image): string
    {
        ob_start();
        $encoded = $encode($image);
        $output = (string) ob_get_clean();
        if (!$encoded || $output === '') {
            throw new ImageProcessingException('GD could not encode the image.');
        }

        return $output;
    }
}
