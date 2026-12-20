<?php

declare(strict_types=1);

namespace App\Service\Outbound\Image\ImageFitter;

use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\Model\ImageCapsModel;
use App\Service\Outbound\Image\Model\ImageDimensionsModel;

interface ImageFitterInterface
{
    public const int MAX_SOURCE_PIXELS = 24_000_000;

    /** @throws ImageProcessingException */
    public function normalizeJpeg(string $bytes): string;

    /** @throws ImageProcessingException */
    public function fitWithin(string $bytes, ImageCapsModel $caps): string;

    /** @throws ImageProcessingException */
    public function buildPreview(string $bytes, int $maxWidth): string;

    /** @throws ImageProcessingException */
    public function readDimensions(string $bytes): ImageDimensionsModel;
}
