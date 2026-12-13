<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

/** What one sweep owes its readers, in the order it runs: overdue full builds, day ticks, the other full builds. */
final readonly class DueTrendingWorkModel
{
    /**
     * @param list<DueTrendingBuildModel> $overdueBuilds stalest first
     * @param list<DueTrendingBuildModel> $ticks every one for the day window, least recently updated first
     * @param list<DueTrendingBuildModel> $builds stalest first
     */
    public function __construct(public array $overdueBuilds, public array $ticks, public array $builds)
    {
    }
}
