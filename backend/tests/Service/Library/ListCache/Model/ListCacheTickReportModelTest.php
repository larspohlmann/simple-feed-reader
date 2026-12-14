<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Library\ListCache\Model\ListCacheTickReportModel;
use App\Service\Library\ListCache\Model\ListPagesRebuildReportModel;
use PHPUnit\Framework\TestCase;

final class ListCacheTickReportModelTest extends TestCase
{
    public function testRebuiltUsersAreWorked(): void
    {
        $report = new ListCacheTickReportModel(new ListPagesRebuildReportModel(2, 1), 0);

        self::assertSame(RunVerdict::Worked, $report->runVerdict());
    }

    public function testOnlyDeferredUsersIsOutOfTime(): void
    {
        $report = new ListCacheTickReportModel(new ListPagesRebuildReportModel(0, 3), 0);

        self::assertSame(RunVerdict::OutOfTime, $report->runVerdict());
    }

    public function testOnlyPrunedChangesIsNothingDue(): void
    {
        $report = new ListCacheTickReportModel(new ListPagesRebuildReportModel(0, 0), 5);

        self::assertSame(RunVerdict::NothingDue, $report->runVerdict());
    }
}
