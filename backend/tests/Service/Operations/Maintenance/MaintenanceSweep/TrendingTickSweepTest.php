<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance\MaintenanceSweep;

use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\TrendingBuildReportModel;
use App\Service\Curation\Trending\Model\TrendingRebuildReportModel;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Maintenance\MaintenanceSweep\TrendingTickSweep;
use App\Tests\DbTestCase;
use App\Tests\Support\TrendingFixtures;
use App\Tests\Support\TrendingWiring;
use Symfony\Component\Clock\MockClock;

final class TrendingTickSweepTest extends DbTestCase
{
    public function testRebuildsTheDueWindowsWhileTimeForTheirFirstBuildsIsLeft(): void
    {
        $clock = new MockClock('2031-05-14 12:00:00', 'UTC');

        $report = $this->sweep($clock)->run($clock->now()->modify('+30 seconds'));

        self::assertSame(
            [TrendingWindow::Day, TrendingWindow::Week],
            array_map(static fn (TrendingBuildReportModel $build): TrendingWindow => $build->window, $report->builds),
        );
    }

    public function testLeavesTrendingForTheNextTickOnceTheDeadlineIsReached(): void
    {
        $clock = new MockClock('2031-05-14 12:00:00', 'UTC');

        $report = $this->sweep($clock)->run($clock->now());

        self::assertEquals(new TrendingRebuildReportModel([], [], 2), $report);
        self::assertSame(RunVerdict::OutOfTime, $report->runVerdict());
    }

    private function sweep(MockClock $clock): TrendingTickSweep
    {
        $reader = (new TrendingFixtures($this->entityManager))->owner();
        $reader->setLastLoginAt($clock->now());
        $this->entityManager->flush();

        return new TrendingTickSweep(TrendingWiring::rebuild($this->entityManager, $this->registry(), $clock));
    }
}
