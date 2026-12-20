<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon\Model;

use App\Service\Social\Publishing\Model\MediaLimitsModel;

final readonly class MastodonInstanceLimitsModel
{
    /**
     * @param ?int $declaredMaxCharacters what the instance said; null when it did not, so $maxCharacters is the default
     * @param bool $answered false when the instance could not be asked, so every value is a default
     */
    public function __construct(
        public int $maxCharacters,
        public MediaLimitsModel $media,
        public ?int $declaredMaxCharacters,
        public bool $answered,
    ) {
    }
}
