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

        return max($builtAt, $this->tickedAtByWindow[$window->value] ?? $builtAt);
    }

    /** 0 while the window was never built. */
    public function activeFeedCount(TrendingWindow $window): int
    {
        return $this->activeFeedCountByWindow[$window->value] ?? 0;
    }

    /** Null while the window was never built: it is due now. */
    public function computeDueAt(TrendingWindow $window): ?\DateTimeImmutable
    {
        return $this->findBuiltAt($window)?->modify(\sprintf('+%d seconds', $window->rebuildIntervalSeconds()));
    }

    /** A ticking window may change at its next tick, any other at its next build; null while one was never built. */
    public function computeNextBuildDueAt(): ?\DateTimeImmutable
    {
        $nextChanges = array_map($this->computeNextChangeAt(...), TrendingWindow::cases());

        return \in_array(null, $nextChanges, true) ? null : min($nextChanges);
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

    private function computeNextChangeAt(TrendingWindow $window): ?\DateTimeImmutable
    {
        $tickSeconds = $window->tickIntervalSeconds();
        if ($tickSeconds === null) {
            return $this->computeDueAt($window);
        }

        return $this->findUpdatedAt($window)?->modify(\sprintf('+%d seconds', $tickSeconds));
    }
}
