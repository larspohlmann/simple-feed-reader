<?php

declare(strict_types=1);

namespace App\Dto\Trending;

final readonly class UpdateStoryFollowRequest
{
    public function __construct(
        public bool $includeInDigest,
    ) {
    }
}
