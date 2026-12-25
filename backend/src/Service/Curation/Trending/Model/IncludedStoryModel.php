<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

/** A followed story that its reader wants in the digest. */
final readonly class IncludedStoryModel
{
    public function __construct(
        public int $storyId,
        public string $headline,
    ) {
    }
}
