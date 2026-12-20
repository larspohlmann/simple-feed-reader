<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing\Model;

final readonly class MediaReferenceModel
{
    public function __construct(
        public string $stagedId,
        public string $altText,
    ) {
    }
}
