<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Foundation\RunVerdict\VerdictReport\VerdictReportInterface;

final readonly class TrendingRebuildReportModel implements VerdictReportInterface
{
    /**
     * @param list<TrendingBuildReportModel> $builds
     * @param list<TrendingTickReportModel> $ticks
     */
    public function __construct(public array $builds, public array $ticks = [], public int $skippedForTime = 0)
    {
    }

    public static function none(): self
    {
        return new self([]);
    }

    public function storyCount(): int
    {
        return array_sum(array_map(
            static fn (TrendingBuildReportModel $build): int => $build->storyCount,
            $this->builds,
        ));
    }

    public function runVerdict(): RunVerdict
    {
        $started = \count($this->builds) + \count($this->ticks);
        if (0 === $started && $this->skippedForTime > 0) {
            return RunVerdict::OutOfTime;
        }

        return RunVerdict::fromWorkDone($started);
    }

    /**
     * @return array{builds: list<array{
     *   window: string, entryCount: int, storyCount: int, durationMs: int, peakMemoryBytes: int
     * }>, ticks: list<array{
     *   userId: int, tickedAt: string, arrived: int, kept: int, created: int, merged: int, durationMs: int,
     *   peakMemoryBytes: int,
     * }>}
     */
    public function toLogContext(): array
    {
        return [
            'builds' => array_map(
                static fn (TrendingBuildReportModel $build): array => $build->toLogContext(),
                $this->builds,
            ),
            'ticks' => array_map(
                static fn (TrendingTickReportModel $tick): array => $tick->toLogContext(),
                $this->ticks,
            ),
        ];
    }
}
