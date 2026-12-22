<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing;

use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Media\StagedMediaStore;
use App\Service\Social\Media\StagedVideoStore;
use App\Service\Social\Publishing\Exception\SocialMediaRefusedException;
use App\Service\Social\Publishing\Model\MediaAttachmentModel;
use App\Service\Social\Publishing\Model\PublicationModel;
use App\Service\Social\Publishing\Model\VideoAttachmentModel;

/** Turns a draft's references into what was staged: a video, or else images and GIFs. */
final readonly class DraftMedia
{
    public function __construct(
        private StagedVideoStore $stagedVideos,
        private StagedMediaStore $stagedMedia,
    ) {
    }

    /**
     * @throws StagedMediaNotFoundException
     * @throws SocialMediaRefusedException when a video does not come alone
     */
    public function attachMedia(int $ownerId, PublicationModel $publication): PublicationModel
    {
        $references = $publication->draft->media;
        $media = [];
        foreach ($references as $reference) {
            $video = $this->stagedVideos->findVideo($ownerId, $reference->stagedId);
            if (null === $video) {
                $staged = $this->stagedMedia->requireOwned($ownerId, $reference->stagedId);
                $media[] = new MediaAttachmentModel($staged, $reference->altText);
                continue;
            }
            if (\count($references) > 1) {
                throw new SocialMediaRefusedException('A video is posted on its own.');
            }

            return $publication->withVideo(new VideoAttachmentModel($video, $reference->altText));
        }

        return $publication->withMedia($media);
    }
}
