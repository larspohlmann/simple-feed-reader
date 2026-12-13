<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

/**
 * The stories a reader is shown in a shorter window, which a longer one leaves out unless one of its members there
 * is older than $windowStart: the longer window would add nothing to what the shorter one shows (D41).
 */
final readonly class ShorterWindowStoriesModel
{
    /** @param non-empty-list<int> $storyIds */
    public function __construct(
        public array $storyIds,
        public \DateTimeImmutable $windowStart,
    ) {
    }
}
