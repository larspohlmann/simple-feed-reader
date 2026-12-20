<?php

declare(strict_types=1);

namespace App\Service\Outbound\Image\ImageFitter;

use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\Model\ImageCapsModel;
use App\Service\Outbound\Image\Model\ImageDimensionsModel;

interface ImageFitterInterface
{
    /**
     * Applies the EXIF orientation and re-encodes as JPEG, keeping no metadata.
     *
     * @throws ImageProcessingException
     */
    public function normalizeJpeg(string $bytes): string;

    /**
     * Returns the bytes unchanged when they fit the caps, else a smaller image
     * (JPEG, or PNG when it carries alpha).
     *
     * @throws ImageProcessingException
     */
    public function fitWithin(string $bytes, ImageCapsModel $caps): string;

    /**
     * A JPEG at most $maxWidth wide; the first frame of a GIF.
     *
     * @throws ImageProcessingException
     */
    public function buildPreview(string $bytes, int $maxWidth): string;

    /**
     * Read from the header, without decoding.
     *
     * @throws ImageProcessingException
     */
    public function readDimensions(string $bytes): ImageDimensionsModel;
}
