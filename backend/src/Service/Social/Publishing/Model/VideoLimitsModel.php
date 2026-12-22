<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing\Model;

use App\Service\Social\Media\Model\StagedVideoModel;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;

/** What video a network takes; what is not known about a video is left to the network to judge. */
final readonly class VideoLimitsModel
{
    /**
     * @param list<string> $mimeTypes
     * @param ?int         $maxDurationMs null when the network sets no length cap
     * @param ?int         $maxPixels null when the network sets no pixel cap
     */
    public function __construct(
        public array $mimeTypes,
        public int $maxBytes,
        public ?int $maxDurationMs,
        public ?int $maxPixels,
    ) {
    }

    #[\NoDiscard]
    public function withMaxBytesAtMost(int $maxBytes): self
    {
        return clone($this, ['maxBytes' => min($this->maxBytes, $maxBytes)]);
    }

    /** @throws SocialMediaRefusedException */
    public function assertAllowsVideo(StagedVideoModel $video): void
    {
        if (!\in_array($video->mimeType, $this->mimeTypes, true)) {
            throw new SocialMediaRefusedException(sprintf('This network does not take %s videos.', $video->mimeType));
        }
        if ($video->sizeBytes > $this->maxBytes) {
            throw new SocialMediaRefusedException('This video is too large for this network.');
        }
        if (null !== $this->maxDurationMs && ($video->facts->durationMs ?? 0) > $this->maxDurationMs) {
            throw new SocialMediaRefusedException('This video is too long for this network.');
        }
        $pixels = ($video->facts->width ?? 0) * ($video->facts->height ?? 0);
        if (null !== $this->maxPixels && $pixels > $this->maxPixels) {
            throw new SocialMediaRefusedException('This video has too many pixels for this network.');
        }
    }
}
