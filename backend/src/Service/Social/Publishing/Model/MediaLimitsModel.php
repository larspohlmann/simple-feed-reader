<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing\Model;

use App\Service\Outbound\Image\Model\ImageCapsModel;
use App\Service\Social\Media\Model\StagedMediaModel;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;

/** What a network takes in one post: how many images, which types, how big, how long their alt text, what video. */
final readonly class MediaLimitsModel
{
    private const string GIF = 'image/gif';

    /**
     * @param list<string> $mimeTypes
     * @param ?int         $maxPixels null when the network sets no pixel cap
     * @param ?int         $maxAltText null when the network sets no alt text limit
     * @param ?VideoLimitsModel $video null when the network takes no video
     */
    public function __construct(
        public int $maxAttachments,
        public array $mimeTypes,
        public int $maxBytes,
        public ?int $maxPixels,
        public ?int $maxAltText,
        public bool $takesAnimatedGif,
        public int $maxAnimatedBytes,
        public ?VideoLimitsModel $video = null,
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
        $this->assertAnimatedGifStandsAlone($media);
    }

    #[\NoDiscard]
    public function withVideo(?VideoLimitsModel $video): self
    {
        return clone($this, ['video' => $video]);
    }

    /** @throws SocialMediaRefusedException */
    public function assertAllowsVideo(VideoAttachmentModel $video): void
    {
        if (null === $this->video) {
            throw new SocialMediaRefusedException('This network takes no video.');
        }
        $this->assertAllowsAltText($video->altText, 'A video description');
        $this->video->assertAllowsVideo($video->video);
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
        $this->assertAllowsAltText($attachment->altText, 'An image description');
    }

    private function assertAllowsAltText(string $altText, string $subject): void
    {
        if (null !== $this->maxAltText && mb_strlen($altText) > $this->maxAltText) {
            throw new SocialMediaRefusedException(
                sprintf('%s holds %d characters on this network.', $subject, $this->maxAltText),
            );
        }
    }

    /** @param list<MediaAttachmentModel> $media */
    private function assertAnimatedGifStandsAlone(array $media): void
    {
        $isAnimated = static fn (MediaAttachmentModel $attachment): bool => $attachment->media->animated;
        if (\count($media) > 1 && array_any($media, $isAnimated)) {
            throw new SocialMediaRefusedException('An animated GIF is posted on its own, without other images.');
        }
    }

    private function exceedsCaps(StagedMediaModel $media): bool
    {
        return \strlen($media->bytes) > $this->maxAnimatedBytes
            || (null !== $this->maxPixels && $media->width * $media->height > $this->maxPixels);
    }
}
