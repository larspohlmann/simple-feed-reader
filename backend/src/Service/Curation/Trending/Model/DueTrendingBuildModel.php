<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

use App\Enum\TrendingWindow;

final readonly class DueTrendingBuildModel
{
    public function __construct(
        public int $userId,
        public TrendingWindow $window,
        public TrendingLastBuildsModel $lastBuilds,
    ) {
    }

    /** Never-built pairs come before any built one. */
    public function lastBuiltTimestamp(): int
    {
        return $this->lastBuilds->findBuiltAt($this->window)?->getTimestamp() ?? PHP_INT_MIN;
    }

    /** Never-built windows come before any built one. */
    public function lastUpdatedTimestamp(): int
    {
        return $this->lastBuilds->findUpdatedAt($this->window)?->getTimestamp() ?? PHP_INT_MIN;
    }

    /** Never built, or unbuilt for twice its interval: it runs ahead of the ticks, which could starve it otherwise. */
    public function isOverdueAt(\DateTimeImmutable $now): bool
    {
        $builtAt = $this->lastBuilds->findBuiltAt($this->window);

        return $builtAt === null
            || $now->getTimestamp() - $builtAt->getTimestamp() >= 2 * $this->window->rebuildIntervalSeconds();
    }
}
