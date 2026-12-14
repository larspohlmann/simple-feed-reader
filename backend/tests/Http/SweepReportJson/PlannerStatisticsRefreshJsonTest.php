<?php

declare(strict_types=1);

namespace App\Tests\Http\SweepReportJson;

use App\Http\SweepReportJson\PlannerStatisticsRefreshJson;
use App\Service\Operations\Maintenance\Model\PlannerStatisticsRefresh;
use PHPUnit\Framework\TestCase;

final class PlannerStatisticsRefreshJsonTest extends TestCase
{
    public function testEachOutcomeReadsAsItsOwnFigures(): void
    {
        self::assertSame(
            [
                ['refreshed' => false, 'failed' => false],
                ['refreshed' => false, 'failed' => false],
                ['refreshed' => true, 'failed' => false],
                ['refreshed' => false, 'failed' => true],
            ],
            array_map(new PlannerStatisticsRefreshJson()->figures(...), PlannerStatisticsRefresh::cases()),
        );
    }

    public function testAnotherSweepsReportIsLeftToItsOwnMapper(): void
    {
        self::assertNull(new PlannerStatisticsRefreshJson()->figures(new \stdClass()));
    }
}
