<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing\Model;

use App\Service\Social\Media\Model\StagedMediaModel;

final readonly class MediaAttachmentModel
{
    public function __construct(
        public StagedMediaModel $media,
        public string $altText,
    ) {
    }

    public function uploadKey(): string
    {
        return $this->media->id . "\n" . $this->altText;
    }
}
