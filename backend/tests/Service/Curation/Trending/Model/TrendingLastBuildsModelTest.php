<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Model;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\TrendingLastBuildsModel;
use PHPUnit\Framework\TestCase;

final class TrendingLastBuildsModelTest extends TestCase
{
    public function testTheNextChangeIsDueOneTickAfterTheDaysBuild(): void
    {
        $builds = new TrendingLastBuildsModel(
            ['day' => self::utc('2031-05-14 10:00:00'), 'week' => self::utc('2031-05-14 09:30:00')],
            [],
            [],
        );

        self::assertEquals(self::utc('2031-05-14 10:05:00'), $builds->computeNextBuildDueAt());
    }

    public function testTheNextChangeIsTheWeeksBuildWhenItIsDueBeforeTheNextTick(): void
    {
        $builds = new TrendingLastBuildsModel(
            [
                'day' => self::utc('2031-05-14 10:00:00'),
                'week' => self::utc('2031-05-14 10:02:00')->modify(
                    \sprintf('-%d seconds', TrendingWindow::Week->rebuildIntervalSeconds()),
                ),
            ],
            [],
            [],
        );

        self::assertEquals(self::utc('2031-05-14 10:02:00'), $builds->computeNextBuildDueAt());
    }

    public function testTheNextChangeIsDueOneTickAfterTheDaysLatestUpdate(): void
    {
        $builds = new TrendingLastBuildsModel(
            ['day' => self::utc('2031-05-14 10:00:00'), 'week' => self::utc('2031-05-14 09:45:00')],
            [],
            [],
            ['day' => self::utc('2031-05-14 10:25:00')],
        );

        self::assertEquals(self::utc('2031-05-14 10:30:00'), $builds->computeNextBuildDueAt());
    }

    public function testATickAloneGivesNoNextChangeWhileTheWeekWasNeverBuilt(): void
    {
        $builds = new TrendingLastBuildsModel(
            ['day' => self::utc('2031-05-14 10:00:00')],
            [],
            [],
            ['day' => self::utc('2031-05-14 10:25:00')],
        );

        self::assertNull($builds->computeNextBuildDueAt());
    }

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
        $builds = new TrendingLastBuildsModel(
            ['day' => self::utc('2031-05-14 10:00:00')],
            [],
            [],
            ['day' => self::utc('2031-05-14 09:55:00')],
        );

        self::assertEquals(self::utc('2031-05-14 10:00:00'), $builds->findUpdatedAt(TrendingWindow::Day));
        self::assertEquals(
            self::utc('2031-05-14 10:00:00'),
            (new TrendingLastBuildsModel(['day' => self::utc('2031-05-14 10:00:00')], [], []))
                ->findUpdatedAt(TrendingWindow::Day),
        );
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

    public function testNoNextBuildTimeWhileAWindowWasNeverBuilt(): void
    {
        $builds = new TrendingLastBuildsModel(['day' => self::utc('2031-05-14 10:00:00')], [], []);

        self::assertNull($builds->computeNextBuildDueAt());
    }

    public function testAWindowIsDueItsIntervalAfterItsBuild(): void
    {
        $builds = new TrendingLastBuildsModel(['day' => self::utc('2031-05-14 10:00:00')], [], []);

        self::assertEquals(self::utc('2031-05-14 10:10:00'), $builds->computeDueAt(TrendingWindow::Day));
    }

    public function testAWindowNeverBuiltHasNoDueTime(): void
    {
        $builds = new TrendingLastBuildsModel(['day' => self::utc('2031-05-14 10:00:00')], [], []);

        self::assertNull($builds->computeDueAt(TrendingWindow::Week));
    }

    private static function utc(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }
}
