<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing\Model;

use App\Service\Social\Media\Model\StagedMediaModel;

/** A staged image resolved for sending, with its alt text. */
final readonly class MediaAttachmentModel
{
    public function __construct(
        public StagedMediaModel $media,
        public string $altText,
    ) {
    }
}
