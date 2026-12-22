<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing\Model;

use App\Service\Social\Media\Model\StagedVideoModel;

final readonly class VideoAttachmentModel
{
    public function __construct(
        public StagedVideoModel $video,
        public string $altText,
    ) {
    }

    public function uploadKey(): string
    {
        return $this->video->id . "\n" . $this->altText;
    }
}
