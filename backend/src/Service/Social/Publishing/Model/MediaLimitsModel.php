<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing\Model;

use App\Service\Outbound\Image\Model\ImageCapsModel;
use App\Service\Social\Media\Model\StagedMediaModel;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;

/** What a network takes in one post: how many images, which types, how big, and how long their alt text may be. */
final readonly class MediaLimitsModel
{
    private const string GIF = 'image/gif';

    /**
     * @param list<string> $mimeTypes
     * @param ?int         $maxPixels null when the network sets no pixel cap
     * @param ?int         $maxAltText null when the network sets no alt text limit
     * @param ?int         $maxAnimatedBytes null when an animated GIF is held to the same byte cap as an image
     */
    public function __construct(
        public int $maxAttachments,
        public array $mimeTypes,
        public int $maxBytes,
        public ?int $maxPixels,
        public ?int $maxAltText,
        public bool $takesAnimatedGif,
        public ?int $maxAnimatedBytes = null,
    ) {
    }

    public function animatedByteCap(): int
    {
        return $this->maxAnimatedBytes ?? $this->maxBytes;
    }

    /**
     * @param list<MediaAttachmentModel> $media
     *
     * @throws SocialMediaRefusedException
     */
    public function assertAllowsMedia(array $media): void
    {
        if (\count($media) > $this->maxAttachments) {
            throw new SocialMediaRefusedException(
                sprintf('This network takes %d images in one post.', $this->maxAttachments),
            );
        }
        foreach ($media as $attachment) {
            $this->assertAllowsAttachment($attachment);
        }
        $this->assertAnimatedGifStandsAlone($media);
    }

    public function toImageCaps(): ImageCapsModel
    {
        return new ImageCapsModel($this->maxBytes, $this->maxPixels);
    }

    private function assertAllowsAttachment(MediaAttachmentModel $attachment): void
    {
        $mimeType = $attachment->media->mimeType;
        if (!\in_array($mimeType, $this->mimeTypes, true)) {
            throw new SocialMediaRefusedException(sprintf('This network does not take %s images.', $mimeType));
        }
        if (self::GIF === $mimeType && $attachment->media->animated && !$this->takesAnimatedGif) {
            throw new SocialMediaRefusedException('This network does not take animated GIFs.');
        }
        if ($attachment->media->animated && $this->exceedsCaps($attachment->media)) {
            throw new SocialMediaRefusedException('This animated GIF is too large for this network.');
        }
        if (null !== $this->maxAltText && mb_strlen($attachment->altText) > $this->maxAltText) {
            throw new SocialMediaRefusedException(
                sprintf('An image description holds %d characters on this network.', $this->maxAltText),
            );
        }
    }

    /** @param list<MediaAttachmentModel> $media */
    private function assertAnimatedGifStandsAlone(array $media): void
    {
        if (\count($media) < 2) {
            return;
        }
        foreach ($media as $attachment) {
            if ($attachment->media->animated) {
                throw new SocialMediaRefusedException('An animated GIF is posted on its own, without other images.');
            }
        }
    }

    private function exceedsCaps(StagedMediaModel $media): bool
    {
        return \strlen($media->bytes) > $this->animatedByteCap()
            || (null !== $this->maxPixels && $media->width * $media->height > $this->maxPixels);
    }
}
