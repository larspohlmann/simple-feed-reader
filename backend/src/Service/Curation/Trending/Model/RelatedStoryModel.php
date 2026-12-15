<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

/** The story an article joined most recently, and whether the reader follows it. */
final readonly class RelatedStoryModel
{
    public function __construct(
        public int $storyId,
        public bool $followed,
    ) {
    }
}
