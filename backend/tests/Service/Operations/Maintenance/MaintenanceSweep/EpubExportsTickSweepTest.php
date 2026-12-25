<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Maintenance\MaintenanceSweep;

use App\Enum\PlannedTask;
use App\Service\Library\EpubExport\EpubExportSweep;
use App\Service\Library\EpubExport\Model\EpubExportSweepReportModel;
use App\Service\Operations\Maintenance\MaintenanceSweep\EpubExportsTickSweep;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsEpubExports;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class EpubExportsTickSweepTest extends DbTestCase
{
    use ClockSensitiveTrait;
    use SeedsEpubExports;

    /** @return iterable<string, array{string, int, int}> */
    public static function deadlines(): iterable
    {
        yield 'room for a step' => ['+5 seconds', 1, 0];
        yield 'no room for a step' => ['+4 seconds', 0, 1];
    }

    #[DataProvider('deadlines')]
    public function testTheTickDeadlineReachesTheSweep(string $window, int $steps, int $leftForTime): void
    {
        $clock = self::mockTime('2026-12-25 10:00:00');
        $this->seedEpubExport('2026-12-25 09:00:00');

        $report = $this->tickSweep()->run($clock->now()->modify($window));

        self::assertSame($steps, $report->steps);
        self::assertSame($leftForTime, $report->leftForTime);
    }

    public function testNamesItsTaskAndItsIdleReport(): void
    {
        self::assertSame([PlannedTask::EpubExports], $this->tickSweep()->plannedTasks());
        self::assertEquals(EpubExportSweepReportModel::none(), $this->tickSweep()->idleReport());
    }

    private function tickSweep(): EpubExportsTickSweep
    {
        $sweep = self::getContainer()->get(EpubExportSweep::class);
        self::assertInstanceOf(EpubExportSweep::class, $sweep);

        return new EpubExportsTickSweep($sweep);
    }
}
