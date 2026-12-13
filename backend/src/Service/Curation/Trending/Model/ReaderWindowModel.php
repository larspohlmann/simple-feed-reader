<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

use App\Enum\TrendingWindow;

/** One reader's cut of a window: a story shows when at least $minimumOutlets of their feeds ran it (D38). */
final readonly class ReaderWindowModel
{
    public function __construct(
        public int $userId,
        public TrendingWindow $window,
        public int $minimumOutlets,
        /** null while no shorter window shows the reader a story */
        public ?ShorterWindowStoriesModel $shorterWindowStories,
        /** a story is rising when RISING_SOURCES of its sources first appear at or after this */
        public \DateTimeImmutable $risingSince,
    ) {
    }
}
