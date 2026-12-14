<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Refresh\Model;

use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Ingestion\Refresh\Model\RefreshReportModel;
use PHPUnit\Framework\TestCase;

final class RefreshReportModelTest extends TestCase
{
    public function testAbortedReportIsAborted(): void
    {
        $report = RefreshReportModel::aborted(5, 1, 1, 1, 0, 2);

        self::assertTrue($report->isAborted());
    }

    public function testBusyReportIsNotAborted(): void
    {
        $report = RefreshReportModel::busy();

        self::assertFalse($report->isAborted());
    }

    public function testFinishedReportIsNotAborted(): void
    {
        $report = RefreshReportModel::finished(5, 5, 0, 0, 0, 0, 0, 0);

        self::assertFalse($report->isAborted());
    }

    public function testBusyIsWorked(): void
    {
        self::assertSame(RunVerdict::Worked, RefreshReportModel::busy()->runVerdict());
    }

    public function testAbortedIsFailed(): void
    {
        self::assertSame(RunVerdict::Failed, RefreshReportModel::aborted(5, 1, 1, 1, 0, 2)->runVerdict());
    }

    public function testFetchedFeedsAreWorked(): void
    {
        self::assertSame(RunVerdict::Worked, RefreshReportModel::finished(5, 5, 0, 0, 0, 0, 0, 0)->runVerdict());
    }

    public function testOnlyThrottledFeedsAreWorked(): void
    {
        self::assertSame(RunVerdict::Worked, RefreshReportModel::finished(2, 0, 0, 0, 2, 0, 0, 0)->runVerdict());
    }

    public function testAnEmptyCompletedPassIsNothingDue(): void
    {
        self::assertSame(RunVerdict::NothingDue, RefreshReportModel::finished(0, 0, 0, 0, 0, 0, 0, 0)->runVerdict());
    }

    public function testOnlyNotModifiedFeedsAreWorked(): void
    {
        self::assertSame(RunVerdict::Worked, RefreshReportModel::finished(2, 0, 2, 0, 0, 0, 0, 0)->runVerdict());
    }

    public function testOnlyFailedFeedsAreWorked(): void
    {
        self::assertSame(RunVerdict::Worked, RefreshReportModel::finished(2, 0, 0, 2, 0, 0, 0, 0)->runVerdict());
    }
}
