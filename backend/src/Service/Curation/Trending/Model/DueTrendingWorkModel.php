<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

/** What one sweep owes its readers: day ticks, run first, then full builds stalest first. */
final readonly class DueTrendingWorkModel
{
    /**
     * @param list<DueTrendingBuildModel> $ticks every one for the day window
     * @param list<DueTrendingBuildModel> $builds
     */
    public function __construct(public array $ticks, public array $builds)
    {
    }
}
