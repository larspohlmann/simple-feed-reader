<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

use App\Enum\TrendingWindow;

/** How many sources first wrote about a story since an instant. */
final readonly class NewSourcesModel
{
    public function __construct(
        public int $count,
        public \DateTimeImmutable $since,
    ) {
    }

    public function isRising(): bool
    {
        return $this->count >= TrendingWindow::RISING_SOURCES;
    }
}
