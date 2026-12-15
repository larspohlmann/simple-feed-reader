<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

use App\Enum\TrendingWindow;

/** When each window of one user was last built and ticked, how long that took and how many feeds were active in it. */
final readonly class TrendingLastBuildsModel
{
    /**
     * @param array<string, \DateTimeImmutable> $builtAtByWindow built_at in UTC
     * @param array<string, int> $durationMillisecondsByWindow
     * @param array<string, int> $activeFeedCountByWindow
     * @param array<string, \DateTimeImmutable> $tickedAtByWindow ticked_at in UTC; cleared by a build
     * @param array<string, int> $tickDurationMillisecondsByWindow
     */
    public function __construct(
        private array $builtAtByWindow,
        private array $durationMillisecondsByWindow,
        private array $activeFeedCountByWindow,
        private array $tickedAtByWindow = [],
        private array $tickDurationMillisecondsByWindow = [],
    ) {
    }

    public function findBuiltAt(TrendingWindow $window): ?\DateTimeImmutable
    {
        return $this->builtAtByWindow[$window->value] ?? null;
    }

    /** When the window's list last changed, by a full build or a tick; null while it was never built. */
    public function findUpdatedAt(TrendingWindow $window): ?\DateTimeImmutable
    {
        $builtAt = $this->findBuiltAt($window);
        if ($builtAt === null) {
            return null;
        }

        return $this->tickedAtByWindow[$window->value] ?? $builtAt;
    }

    /** 0 while the window was never built. */
    public function activeFeedCount(TrendingWindow $window): int
    {
        return $this->activeFeedCountByWindow[$window->value] ?? 0;
    }

    /** The last build's duration, or the window's estimate when it was never built. */
    public function expectedDurationMilliseconds(TrendingWindow $window): int
    {
        return $this->durationMillisecondsByWindow[$window->value] ?? $window->firstBuildEstimateMilliseconds();
    }

    /** The last day tick's duration, or the estimate when none was measured since the last build. */
    public function expectedTickMilliseconds(): int
    {
        return $this->tickDurationMillisecondsByWindow[TrendingWindow::Day->value]
            ?? TrendingWindow::Day->firstTickEstimateMilliseconds();
    }
}
