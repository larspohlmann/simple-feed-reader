<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport;

use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\Exception\ImageUnavailableException;
use App\Service\Outbound\Image\Exception\InvalidImageUrlException;
use App\Service\Outbound\Image\ImageFitter\ImageFitterInterface;
use App\Service\Outbound\Image\ImageProxy\ImageProxyInterface;
use Psr\Log\LoggerInterface;

final readonly class EpubImageLoader
{
    public const int MAX_WIDTH = 1200;

    public function __construct(
        private ImageProxyInterface $imageProxy,
        private ImageFitterInterface $imageFitter,
        private LoggerInterface $logger,
    ) {
    }

    /** @return string|null the image as JPEG, null when it cannot be loaded */
    public function load(string $imageUrl): ?string
    {
        try {
            return $this->imageFitter->buildPreview($this->imageProxy->fetch($imageUrl)->bytes, self::MAX_WIDTH);
        } catch (ImageUnavailableException | InvalidImageUrlException | ImageProcessingException $exception) {
            $this->logger->debug('An image is left out of a book.', ['url' => $imageUrl, 'exception' => $exception]);

            return null;
        }
    }
}
