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

    public function lastUpdatedTimestamp(): int
    {
        return $this->lastBuilds->findUpdatedAt($this->window)?->getTimestamp() ?? PHP_INT_MIN;
    }

    /** Null when never built: a first build is due from the start, with no moment to date it by. */
    public function findBuildDueSince(): ?\DateTimeImmutable
    {
        return $this->lastBuilds->findBuiltAt($this->window)
            ?->modify(\sprintf('+%d seconds', $this->window->rebuildIntervalSeconds()));
    }

    public function findTickDueSince(): ?\DateTimeImmutable
    {
        return $this->lastBuilds->findUpdatedAt($this->window);
    }

    /** Never built, or unbuilt for twice its interval: it runs ahead of the ticks, which could starve it otherwise. */
    public function isOverdueAt(\DateTimeImmutable $now): bool
    {
        $builtAt = $this->lastBuilds->findBuiltAt($this->window);

        return $builtAt === null
            || $now->getTimestamp() - $builtAt->getTimestamp() >= 2 * $this->window->rebuildIntervalSeconds();
    }
}
