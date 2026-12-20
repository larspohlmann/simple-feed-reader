<?php

declare(strict_types=1);

namespace App\Service\Social\Publishing\Model;

/** An image the user staged and chose for a post, named by its staged id, with the alt text they wrote. */
final readonly class MediaReferenceModel
{
    public function __construct(
        public string $stagedId,
        public string $altText,
    ) {
    }
}
