<?php

declare(strict_types=1);

namespace App\Service\Social\Media;

use App\Entity\User;
use App\Service\Outbound\Image\Exception\GuardedImageUnavailableException;
use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\GuardedImageDownloader\GuardedImageDownloaderInterface;
use App\Service\Outbound\Image\ImageFitter\ImageFitterInterface;
use App\Service\Outbound\Image\Support\GifFrames;
use App\Service\Outbound\Image\Support\ImageMagicBytes;
use App\Service\Outbound\Image\Support\ImageMetadata;
use App\Service\Social\Media\Exception\MediaTooLargeException;
use App\Service\Social\Media\Exception\MediaTypeUnsupportedException;
use App\Service\Social\Media\Exception\NotAnImageUrlException;
use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedMediaModel;
use Symfony\Component\Uid\Uuid;

/** Checks an uploaded or fetched image by what its bytes are, normalises it, and stages it for the user's next post. */
final readonly class MediaStaging
{
    public const int MAX_BYTES = 20_000_000;
    public const int PREVIEW_WIDTH = 200;
    public const array ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    private const string JPEG = 'image/jpeg';

    public function __construct(
        private ImageFitterInterface $fitter,
        private GuardedImageDownloaderInterface $downloader,
        private StagedMediaStore $store,
    ) {
    }

    /**
     * @throws MediaTooLargeException
     * @throws MediaTypeUnsupportedException
     */
    public function stageBytes(User $user, string $bytes): StagedMediaModel
    {
        $mimeType = $this->requireAcceptedType($bytes);
        $this->assertWithinBytes($bytes);
        $this->assertNotAnimated($bytes);

        try {
            $media = $this->buildMedia($user->requireId(), $mimeType, $bytes);
        } catch (ImageProcessingException $exception) {
            throw new MediaTypeUnsupportedException('The image cannot be read.', 0, $exception);
        }
        $this->store->saveMedia($media);

        return $media;
    }

    /**
     * @throws MediaTooLargeException
     * @throws MediaTypeUnsupportedException
     * @throws NotAnImageUrlException
     */
    public function stageUrl(User $user, string $url): StagedMediaModel
    {
        try {
            $downloaded = $this->downloader->downloadUpTo($url, self::MAX_BYTES);
        } catch (GuardedImageUnavailableException $exception) {
            throw new NotAnImageUrlException('The address cannot be fetched as an image.', 0, $exception);
        }

        return $this->stageBytes($user, $downloaded->bytes);
    }

    /** @throws ImageProcessingException */
    private function buildMedia(int $ownerId, string $mimeType, string $bytes): StagedMediaModel
    {
        $this->assertWithinPixels($bytes);
        $normalised = self::JPEG === $mimeType
            ? $this->fitter->normalizeJpeg($bytes)
            : ImageMetadata::stripMetadata($bytes, $mimeType);
        $dimensions = $this->fitter->readDimensions($normalised);

        return new StagedMediaModel(
            Uuid::v7()->toRfc4122(),
            $ownerId,
            MediaType::Image,
            $mimeType,
            $normalised,
            $dimensions->width,
            $dimensions->height,
            GifFrames::isAnimated($normalised),
            'data:image/jpeg;base64,' . base64_encode($this->fitter->buildPreview($normalised, self::PREVIEW_WIDTH)),
        );
    }

    private function requireAcceptedType(string $bytes): string
    {
        $mimeType = ImageMagicBytes::detectType($bytes);
        if (null === $mimeType || !\in_array($mimeType, self::ACCEPTED_TYPES, true)) {
            throw new MediaTypeUnsupportedException('Only JPEG, PNG, GIF and WebP images can be posted.');
        }

        return $mimeType;
    }

    private function assertWithinBytes(string $bytes): void
    {
        if (\strlen($bytes) > self::MAX_BYTES) {
            throw new MediaTooLargeException('The image is larger than ' . self::MAX_BYTES . ' bytes.');
        }
    }

    private function assertNotAnimated(string $bytes): void
    {
        if (GifFrames::isAnimated($bytes)) {
            throw new MediaTypeUnsupportedException('Animated GIFs cannot be posted yet.');
        }
    }

    /** @throws ImageProcessingException */
    private function assertWithinPixels(string $bytes): void
    {
        $dimensions = $this->fitter->readDimensions($bytes);
        if ($dimensions->width * $dimensions->height > ImageFitterInterface::MAX_SOURCE_PIXELS) {
            throw new MediaTooLargeException(
                'The image is larger than ' . ImageFitterInterface::MAX_SOURCE_PIXELS . ' pixels.',
            );
        }
    }
}
