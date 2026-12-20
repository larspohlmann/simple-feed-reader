<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing\Model;

use App\Service\Outbound\Image\Model\ImageCapsModel;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;

/** What a network takes in one post: how many images, which types, how big, and how long their alt text may be. */
final readonly class MediaLimitsModel
{
    private const string GIF = 'image/gif';

    /**
     * @param list<string> $mimeTypes
     * @param ?int         $maxPixels null when the network sets no pixel cap
     * @param ?int         $maxAltText null when the network sets no alt text limit
     */
    public function __construct(
        public int $maxAttachments,
        public array $mimeTypes,
        public int $maxBytes,
        public ?int $maxPixels,
        public ?int $maxAltText,
        public bool $takesAnimatedGif,
    ) {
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
        if (null !== $this->maxAltText && mb_strlen($attachment->altText) > $this->maxAltText) {
            throw new SocialMediaRefusedException(
                sprintf('An image description holds %d characters on this network.', $this->maxAltText),
            );
        }
    }
}
