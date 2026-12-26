<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest;

use App\Service\Outbound\Mail\Digest\Exception\DigestImageNotStoredException;
use App\Service\Outbound\Mail\Digest\Model\DigestImageModel;
use App\Service\Outbound\Mail\Digest\Model\DigestImageSetModel;
use Psr\Log\LoggerInterface;

final readonly class LinkedDigestImages
{
    public function __construct(
        private DigestImageStore $storedImages,
        private DigestLinkBuilder $links,
        private LoggerInterface $logger,
    ) {
    }

    /** @param array<string, DigestImageModel> $images by source URL */
    public function linkImages(array $images, ?string $imageBaseUrl): DigestImageSetModel
    {
        $sourceByUrl = [];

        foreach ($images as $url => $image) {
            try {
                $name = $this->storedImages->saveImage($image);
            } catch (DigestImageNotStoredException $exception) {
                $this->logger->warning('Digest image not stored: {url}', ['url' => $url, 'exception' => $exception]);
                continue;
            }

            $sourceByUrl[$url] = $this->links->imageUrl($name, $imageBaseUrl);
        }

        return new DigestImageSetModel([], $sourceByUrl);
    }
}
