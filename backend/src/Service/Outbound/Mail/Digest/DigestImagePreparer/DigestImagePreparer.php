<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\DigestImagePreparer;

use App\Entity\DigestSettings;
use App\Enum\DigestImageDelivery;
use App\Service\Outbound\Image\Exception\GuardedImageUnavailableException;
use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\GuardedImageDownloader\GuardedImageDownloaderInterface;
use App\Service\Outbound\Image\ImageResizer\ImageResizerInterface;
use App\Service\Outbound\Mail\Digest\EmbeddedDigestImages;
use App\Service\Outbound\Mail\Digest\LinkedDigestImages;
use App\Service\Outbound\Mail\Digest\Model\DigestEntryModel;
use App\Service\Outbound\Mail\Digest\Model\DigestImageKind;
use App\Service\Outbound\Mail\Digest\Model\DigestImageModel;
use App\Service\Outbound\Mail\Digest\Model\DigestImageSetModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use Psr\Log\LoggerInterface;

/**
 * Fetches every thumbnail and favicon a digest's entries reference, resizes each, and hands them on to travel the
 * way the account chose. A distinct URL is fetched once; any fetch or resize failure drops that image, not the mail.
 */
final readonly class DigestImagePreparer implements DigestImagePreparerInterface
{
    private const int THUMBNAIL_WIDTH = 176;
    private const int THUMBNAIL_HEIGHT = 132;
    private const int FAVICON_SIZE = 32;

    public function __construct(
        private GuardedImageDownloaderInterface $downloader,
        private ImageResizerInterface $resizer,
        private LoggerInterface $logger,
        private EmbeddedDigestImages $embeddedImages,
        private LinkedDigestImages $linkedImages,
    ) {
    }

    public function prepareImages(DigestModel $model, DigestSettings $settings): DigestImageSetModel
    {
        $images = $this->fetchImages($model);

        return match ($settings->getImageDelivery()) {
            DigestImageDelivery::Embedded => $this->embeddedImages->attachImages($images),
            DigestImageDelivery::Linked => $this->linkedImages->linkImages($images, $settings->getImageBaseUrl()),
        };
    }

    /** @return array<string, DigestImageModel> by source URL */
    private function fetchImages(DigestModel $model): array
    {
        $images = [];

        foreach ($this->collectRequests($model) as $url => $kind) {
            try {
                $images[$url] = $this->fetchImage($url, $kind);
            } catch (GuardedImageUnavailableException | ImageProcessingException $exception) {
                $this->logger->debug('Digest image skipped: {url}', ['url' => $url, 'exception' => $exception]);
            }
        }

        return $images;
    }

    /**
     * The first sighting of a URL decides its kind.
     *
     * @return array<string, DigestImageKind>
     */
    private function collectRequests(DigestModel $model): array
    {
        $requests = [];

        foreach (self::collectEntries($model) as $card) {
            if ($card->faviconUrl !== null) {
                $requests[$card->faviconUrl] ??= DigestImageKind::Favicon;
            }
            if ($card->imageUrl !== null) {
                $requests[$card->imageUrl] ??= DigestImageKind::Thumbnail;
            }
        }

        return $requests;
    }

    /** @return list<DigestEntryModel> in the order of the mail */
    private static function collectEntries(DigestModel $model): array
    {
        $entries = [];
        foreach ($model->parts as $part) {
            foreach ($part->groups as $group) {
                array_push($entries, ...$group->entries);
            }
        }

        return $entries;
    }

    /**
     * @throws GuardedImageUnavailableException
     * @throws ImageProcessingException
     */
    private function fetchImage(string $url, DigestImageKind $kind): DigestImageModel
    {
        return new DigestImageModel(
            $this->resized($this->downloader->download($url)->bytes, $kind),
            $kind->contentType(),
        );
    }

    /**
     * @throws ImageProcessingException
     */
    private function resized(string $sourceBytes, DigestImageKind $kind): string
    {
        return match ($kind) {
            DigestImageKind::Favicon => $this->resizer->containPng(
                $sourceBytes,
                self::FAVICON_SIZE,
                self::FAVICON_SIZE,
            ),
            DigestImageKind::Thumbnail => $this->resizer->coverJpeg(
                $sourceBytes,
                self::THUMBNAIL_WIDTH,
                self::THUMBNAIL_HEIGHT,
            ),
        };
    }
}
