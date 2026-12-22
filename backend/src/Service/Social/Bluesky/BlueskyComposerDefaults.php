<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky;

use App\Entity\SocialAccount;
use App\Enum\SocialNetwork;
use App\Service\Social\Bluesky\BlueskyPostWriter;
use App\Service\Social\Media\MediaStaging;
use App\Service\Social\Media\VideoStaging;
use App\Service\Social\Publishing\ComposerDefaults\ComposerDefaultsInterface;
use App\Service\Social\Publishing\Model\ComposerDefaultsModel;
use App\Service\Social\Publishing\Model\MediaLimitsModel;
use App\Service\Social\Publishing\Model\PostEmbed\LinkEmbedModel;
use App\Service\Social\Publishing\Model\PublicationModel;
use App\Service\Social\Publishing\Model\VideoLimitsModel;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: SocialNetwork::Bluesky->value)]
final readonly class BlueskyComposerDefaults implements ComposerDefaultsInterface
{
    private const int MAX_IMAGES = 4;
    private const int MAX_IMAGE_BYTES = 2_000_000;
    private const int MAX_ANIMATED_BYTES = 20_000_000;
    private const int MAX_VIDEO_BYTES = 300_000_000;
    private const int MAX_VIDEO_DURATION_MS = 600_000;

    public function resolveDefaults(
        SocialAccount $account,
        PublicationModel $publication,
        \Closure $threadStarter,
    ): ComposerDefaultsModel {
        $defaults = new ComposerDefaultsModel(BlueskyPostWriter::MAX_GRAPHEMES);

        return $publication->embed instanceof LinkEmbedModel
            ? $defaults
            : $defaults->withMedia(self::buildMediaLimits());
    }

    public static function buildMediaLimits(): MediaLimitsModel
    {
        return new MediaLimitsModel(
            maxAttachments: self::MAX_IMAGES,
            mimeTypes: MediaStaging::ACCEPTED_TYPES,
            maxBytes: self::MAX_IMAGE_BYTES,
            maxPixels: null,
            maxAltText: null,
            takesAnimatedGif: true,
            maxAnimatedBytes: self::MAX_ANIMATED_BYTES,
            video: new VideoLimitsModel(
                VideoStaging::ACCEPTED_TYPES,
                self::MAX_VIDEO_BYTES,
                self::MAX_VIDEO_DURATION_MS,
                null,
            ),
        );
    }
}
