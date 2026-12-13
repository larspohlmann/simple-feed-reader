<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Model;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\StoryMatchModel;
use App\Service\Curation\Trending\Model\TrendingBuildReportModel;
use App\Service\Curation\Trending\Model\TrendingRebuildReportModel;
use App\Service\Curation\Trending\Model\TrendingTickReportModel;
use PHPUnit\Framework\TestCase;

final class TrendingRebuildReportModelTest extends TestCase
{
    public function testTheLogContextListsTheTicks(): void
    {
        $build = new TrendingBuildReportModel(
            42,
            TrendingWindow::Week,
            self::utc('2031-05-14 12:00:00'),
            120,
            9,
            0,
            3_000,
            64_000_000,
            new StoryMatchModel([], [], 0),
            0,
        );
        $tick = new TrendingTickReportModel(
            43,
            self::utc('2031-05-14 12:05:00'),
            3,
            new StoryMatchModel([], [], 0),
            800,
            16_000_000,
        );

        $context = (new TrendingRebuildReportModel([$build], [$tick]))->toLogContext();

        self::assertSame([$build->toLogContext()], $context['builds']);
        self::assertSame([$tick->toLogContext()], $context['ticks']);
    }

    public function testAReportWithoutTicksLogsAnEmptyTickList(): void
    {
        self::assertSame(['builds' => [], 'ticks' => []], TrendingRebuildReportModel::none()->toLogContext());
    }

    private static function utc(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }
}
