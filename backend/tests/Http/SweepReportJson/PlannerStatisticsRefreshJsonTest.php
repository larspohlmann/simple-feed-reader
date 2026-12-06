<?php

declare(strict_types=1);

namespace App\Tests\Http\SweepReportJson;

use App\Http\SweepReportJson\PlannerStatisticsRefreshJson;
use App\Service\Operations\Maintenance\Model\PlannerStatisticsRefreshReportModel;
use PHPUnit\Framework\TestCase;

final class PlannerStatisticsRefreshJsonTest extends TestCase
{
    public function testEachOutcomeReadsAsItsOwnFigures(): void
    {
        $json = new PlannerStatisticsRefreshJson();

        self::assertSame(
            [
                ['refreshed' => false, 'failed' => false],
                ['refreshed' => true, 'failed' => false],
                ['refreshed' => false, 'failed' => true],
            ],
            [
                $json->figures(PlannerStatisticsRefreshReportModel::none()),
                $json->figures(PlannerStatisticsRefreshReportModel::refreshed()),
                $json->figures(PlannerStatisticsRefreshReportModel::failed()),
            ],
        );
    }

    public function testAnotherSweepsReportIsLeftToItsOwnMapper(): void
    {
        self::assertNull(new PlannerStatisticsRefreshJson()->figures(new \stdClass()));
    }
}
