<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Model;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\TrendingLastBuildsModel;
use PHPUnit\Framework\TestCase;

final class TrendingLastBuildsModelTest extends TestCase
{
    public function testTheLatestUpdateIsTheTickWhenItCameAfterTheBuild(): void
    {
        $builds = new TrendingLastBuildsModel(
            ['day' => self::utc('2031-05-14 10:00:00')],
            [],
            [],
            ['day' => self::utc('2031-05-14 10:25:00')],
        );

        self::assertEquals(self::utc('2031-05-14 10:25:00'), $builds->findUpdatedAt(TrendingWindow::Day));
    }

    public function testTheLatestUpdateIsTheBuildWhenNoTickFollowedIt(): void
    {
        $builds = new TrendingLastBuildsModel(['day' => self::utc('2031-05-14 10:00:00')], [], []);

        self::assertEquals(self::utc('2031-05-14 10:00:00'), $builds->findUpdatedAt(TrendingWindow::Day));
    }

    public function testAWindowNeverBuiltWasNeverUpdated(): void
    {
        $builds = new TrendingLastBuildsModel([], [], [], ['day' => self::utc('2031-05-14 10:25:00')]);

        self::assertNull($builds->findUpdatedAt(TrendingWindow::Day));
    }

    public function testATicksDurationNeverBecomesTheFullBuildsEstimate(): void
    {
        $builds = new TrendingLastBuildsModel(
            ['day' => self::utc('2031-05-14 10:00:00')],
            ['day' => 5_000],
            [],
            ['day' => self::utc('2031-05-14 10:25:00')],
            ['day' => 800],
        );

        self::assertSame(5_000, $builds->expectedDurationMilliseconds(TrendingWindow::Day));
        self::assertSame(800, $builds->expectedTickMilliseconds());
    }

    public function testATickNeverMeasuredIsEstimatedAtTwoSeconds(): void
    {
        $builds = new TrendingLastBuildsModel(['day' => self::utc('2031-05-14 10:00:00')], ['day' => 5_000], []);

        self::assertSame(2_000, $builds->expectedTickMilliseconds());
    }

    private static function utc(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }
}
