<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Model;

use App\Service\Curation\Trending\Model\StoryAssignmentModel;
use App\Service\Curation\Trending\Model\StoryMatchModel;
use App\Service\Curation\Trending\Model\StoryMemberModel;
use App\Service\Curation\Trending\Model\StoryMergeModel;
use App\Service\Curation\Trending\Model\TrendingStoryModel;
use App\Service\Curation\Trending\Model\TrendingTickReportModel;
use PHPUnit\Framework\TestCase;

final class TrendingTickReportModelTest extends TestCase
{
    public function testTheLogContextNamesEveryFigureOfTheTick(): void
    {
        $report = new TrendingTickReportModel(
            42,
            new \DateTimeImmutable('2031-05-14 12:25:00', new \DateTimeZone('UTC')),
            6,
            new StoryMatchModel(
                [
                    new StoryAssignmentModel(self::group(), 7, [1]),
                    new StoryAssignmentModel(self::group(), 8, [2]),
                    new StoryAssignmentModel(self::group(), null, []),
                ],
                [new StoryMergeModel(7, 9)],
                0,
            ),
            820,
            32_000_000,
        );

        self::assertSame(
            [
                'userId' => 42,
                'tickedAt' => '2031-05-14T12:25:00+00:00',
                'arrived' => 6,
                'kept' => 2,
                'created' => 1,
                'merged' => 1,
                'durationMs' => 820,
                'peakMemoryBytes' => 32_000_000,
            ],
            $report->toLogContext(),
        );
    }

    public function testATickWithNothingArrivedChangedNothingAndCostNothing(): void
    {
        $report = TrendingTickReportModel::nothingArrived(
            42,
            new \DateTimeImmutable('2031-05-14 12:25:00', new \DateTimeZone('UTC')),
        );

        self::assertSame(
            [
                'userId' => 42,
                'tickedAt' => '2031-05-14T12:25:00+00:00',
                'arrived' => 0,
                'kept' => 0,
                'created' => 0,
                'merged' => 0,
                'durationMs' => 0,
                'peakMemoryBytes' => 0,
            ],
            $report->toLogContext(),
        );
    }

    private static function group(): TrendingStoryModel
    {
        $moment = new \DateTimeImmutable('2031-05-14 08:00:00');

        return new TrendingStoryModel([new StoryMemberModel(1, 1, null)], $moment, $moment);
    }
}
