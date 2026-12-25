<?php

declare(strict_types=1);

namespace App\Service\Outbound\Image\ImageFitter;

use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\Model\ImageCapsModel;
use App\Service\Outbound\Image\Model\ImageDimensionsModel;
use App\Service\Outbound\Image\Support\ImageMagicBytes;

final readonly class GdImageFitter implements ImageFitterInterface
{
    private const int NORMALIZED_QUALITY = 90;
    private const int PREVIEW_QUALITY = 75;
    private const int MIN_EDGE = 16;
    private const float BYTE_ESTIMATE_MARGIN = 0.9;

    /** @var list<int> */
    private const array QUALITY_STEPS = [85, 75, 65, 55];

    public function __construct(private int $maxSourcePixels = self::MAX_SOURCE_PIXELS)
    {
    }

    public function normalizeJpeg(string $bytes): string
    {
        return $this->encodeJpeg($this->decodeUpright($bytes), self::NORMALIZED_QUALITY);
    }

    public function fitWithin(string $bytes, ImageCapsModel $caps): string
    {
        $dimensions = $this->readDimensions($bytes);
        if (strlen($bytes) <= $caps->maxBytes && !$this->exceedsPixels($dimensions, $caps)) {
            return $bytes;
        }

        $image = $this->scaleToPixelCap($this->decodeImage($bytes), $caps->maxPixels);
        $keepsAlpha = !$this->isJpeg($bytes) && $this->hasAlpha($image);
        // An opaque PNG, GIF or WebP turns into a JPEG, so its own byte count predicts nothing about the output.
        if ($keepsAlpha || $this->isJpeg($bytes)) {
            $image = $this->scaleToPixelCap($image, $this->estimateFittingPixels($dimensions, $bytes, $caps->maxBytes));
        }

        while ($this->measureLongestEdge($image) >= self::MIN_EDGE) {
            $fitted = $keepsAlpha
                ? $this->encodePng($image)
                : $this->findFittingJpeg($image, $caps->maxBytes);
            if ($fitted !== null && strlen($fitted) <= $caps->maxBytes) {
                return $fitted;
            }
            $image = $this->halveImage($image);
        }

        throw new ImageProcessingException('The image cannot be shrunk under the byte cap.');
    }

    public function buildPreview(string $bytes, int $maxWidth): string
    {
        $image = $this->decodeImage($bytes);
        $orientation = $this->readOrientation($bytes);
        $uprightWidth = match ($orientation) {
            5, 6, 7, 8 => imagesy($image),
            default => imagesx($image),
        };
        if ($uprightWidth > $maxWidth) {
            $image = $this->resizeImage(
                $image,
                max(1, intdiv(imagesx($image) * $maxWidth, $uprightWidth)),
                max(1, intdiv(imagesy($image) * $maxWidth, $uprightWidth)),
            );
        }
        // Turned only once it is small: turning holds a second copy of the image.
        $upright = $this->rotateUpright($image, $orientation);

        return $this->encodeJpeg($this->flattenOnWhite($upright), self::PREVIEW_QUALITY);
    }

    public function readDimensions(string $bytes): ImageDimensionsModel
    {
        return ImageDimensionsModel::fromBytes($bytes)
            ?? throw new ImageProcessingException('The image header is unreadable.');
    }

    private function exceedsPixels(ImageDimensionsModel $dimensions, ImageCapsModel $caps): bool
    {
        return $dimensions->width * $dimensions->height > ($caps->maxPixels ?? PHP_INT_MAX);
    }

    private function decodeImage(string $bytes): \GdImage
    {
        $dimensions = $this->readDimensions($bytes);
        if ($dimensions->width * $dimensions->height > $this->maxSourcePixels) {
            throw new ImageProcessingException('Source image exceeds the pixel cap.');
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new ImageProcessingException('GD could not decode the source image.');
        }
        imagepalettetotruecolor($image);

        return $image;
    }

    private function decodeUpright(string $bytes): \GdImage
    {
        return $this->rotateUpright($this->decodeImage($bytes), $this->readOrientation($bytes));
    }

    private function readOrientation(string $bytes): int
    {
        $stream = fopen('php://memory', 'r+b');
        if ($stream === false) {
            return 1;
        }
        try {
            fwrite($stream, $bytes);
            rewind($stream);
            $exif = @exif_read_data($stream);
        } finally {
            fclose($stream);
        }
        $orientation = ((array) $exif)['Orientation'] ?? 1;

        return is_int($orientation) ? $orientation : 1;
    }

    private function rotateUpright(\GdImage $image, int $orientation): \GdImage
    {
        $mirrored = match ($orientation) {
            2, 5, 7 => $this->mirrorImage($image, IMG_FLIP_HORIZONTAL),
            4 => $this->mirrorImage($image, IMG_FLIP_VERTICAL),
            default => $image,
        };

        return match ($orientation) {
            3 => $this->turnClockwise($mirrored, 180),
            6, 7 => $this->turnClockwise($mirrored, 90),
            5, 8 => $this->turnClockwise($mirrored, -90),
            default => $mirrored,
        };
    }

    private function mirrorImage(\GdImage $image, int $mode): \GdImage
    {
        imageflip($image, $mode);

        return $image;
    }

    private function turnClockwise(\GdImage $image, int $degrees): \GdImage
    {
        $rotated = imagerotate($image, -$degrees, 0);
        if ($rotated === false) {
            throw new ImageProcessingException('GD could not rotate the image.');
        }

        return $rotated;
    }

    private function estimateFittingPixels(ImageDimensionsModel $dimensions, string $bytes, int $maxBytes): ?int
    {
        if (strlen($bytes) <= $maxBytes) {
            return null;
        }
        $linearFactor = sqrt($maxBytes / strlen($bytes)) * self::BYTE_ESTIMATE_MARGIN;

        return max(1, (int) floor($dimensions->width * $dimensions->height * $linearFactor ** 2));
    }

    private function scaleToPixelCap(\GdImage $image, ?int $maxPixels): \GdImage
    {
        $pixels = imagesx($image) * imagesy($image);
        if ($pixels <= ($maxPixels ?? PHP_INT_MAX)) {
            return $image;
        }

        $factor = sqrt($maxPixels / $pixels);

        return $this->resizeImage(
            $image,
            max(1, (int) floor(imagesx($image) * $factor)),
            max(1, (int) floor(imagesy($image) * $factor)),
        );
    }

    private function halveImage(\GdImage $image): \GdImage
    {
        return $this->resizeImage($image, max(1, intdiv(imagesx($image), 2)), max(1, intdiv(imagesy($image), 2)));
    }

    private function resizeImage(\GdImage $image, int $width, int $height): \GdImage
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

    private function measureLongestEdge(\GdImage $image): int
    {
        return max(imagesx($image), imagesy($image));
    }

    private function isJpeg(string $bytes): bool
    {
        return ImageMagicBytes::detectType($bytes) === 'image/jpeg';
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
        return $this->captureEncoded(static fn (\GdImage $flat): bool => imagejpeg($flat, null, $quality), $image);
    }

    private function encodePng(\GdImage $image): string
    {
        imagesavealpha($image, true);

        return $this->captureEncoded(static fn (\GdImage $source): bool => imagepng($source, null, 9), $image);
    }

    private function flattenOnWhite(\GdImage $image): \GdImage
    {
        $canvas = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        return $canvas;
    }

    /** @param callable(\GdImage): bool $encode */
    private function captureEncoded(callable $encode, \GdImage $image): string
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
