<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\DigestImageEmbedder;

use App\Service\Outbound\Image\Exception\GuardedImageUnavailableException;
use App\Service\Outbound\Image\Exception\ImageProcessingException;
use App\Service\Outbound\Image\GuardedImageDownloader\GuardedImageDownloaderInterface;
use App\Service\Outbound\Image\ImageResizer\ImageResizerInterface;
use App\Service\Outbound\Mail\Digest\Model\DigestEntryModel;
use App\Service\Outbound\Mail\Digest\Model\DigestImageKind;
use App\Service\Outbound\Mail\Digest\Model\DigestImageSetModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\Digest\Model\EmbeddedImageModel;
use Psr\Log\LoggerInterface;

/**
 * Fetches every thumbnail and favicon a digest's entries reference, resizes each,
 * and returns them as CID parts keyed by source URL. A distinct URL is fetched
 * once and reused; any fetch or resize failure drops that image, not the mail.
 */
final readonly class DigestImageEmbedder implements DigestImageEmbedderInterface
{
    private const int THUMBNAIL_WIDTH = 176;
    private const int THUMBNAIL_HEIGHT = 132;
    private const int FAVICON_SIZE = 32;

    public function __construct(
        private GuardedImageDownloaderInterface $downloader,
        private ImageResizerInterface $resizer,
        private LoggerInterface $logger,
    ) {
    }

    public function embed(DigestModel $model): DigestImageSetModel
    {
        $images = [];
        $cidByUrl = [];

        foreach ($this->requests($model) as $url => $kind) {
            try {
                $image = $this->embedOne($url, $kind);
            } catch (GuardedImageUnavailableException | ImageProcessingException $exception) {
                $this->logger->debug('Digest image skipped: {url}', ['url' => $url, 'exception' => $exception]);
                continue;
            }

            $cidByUrl[$url] = $image->cid;
            $images[] = $image;
        }

        return new DigestImageSetModel($images, $cidByUrl);
    }

    /**
     * The first sighting of a URL decides its kind.
     *
     * @return array<string, DigestImageKind>
     */
    private function requests(DigestModel $model): array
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
    private function embedOne(string $url, DigestImageKind $kind): EmbeddedImageModel
    {
        return new EmbeddedImageModel(
            'img' . substr(hash('xxh128', $url), 0, 16),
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
