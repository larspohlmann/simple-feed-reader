<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon\Model;

use App\Service\Social\Publishing\Model\MediaLimitsModel;

final readonly class MastodonInstanceLimitsModel
{
    /** @param ?int $declaredMaxCharacters what the instance said; null when it did not, then $maxCharacters is Mastodon's default */
    public function __construct(
        public int $maxCharacters,
        public MediaLimitsModel $media,
        public ?int $declaredMaxCharacters,
    ) {
    }
}
