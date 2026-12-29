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

    public function testABusyLaterPassAddsNothing(): void
    {
        $first = RefreshReportModel::finished(50, 50, 0, 0, 0, 0, 60, 0);

        self::assertSame($first, $first->plus(RefreshReportModel::busy()));
    }

    public function testOnlyABusyReportIsBusy(): void
    {
        self::assertTrue(RefreshReportModel::busy()->isBusy());
        self::assertFalse(RefreshReportModel::finished(5, 5, 0, 0, 0, 0, 0, 0)->isBusy());
        self::assertFalse(RefreshReportModel::aborted(5, 1, 1, 1, 0, 2)->isBusy());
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

    public function testHandledCountsEveryFeedWhoseTurnEnded(): void
    {
        self::assertSame(10, RefreshReportModel::finished(12, 4, 3, 2, 1, 2, 2, 0)->handled());
    }

    public function testALaterPassAddsItsCountersAndDecidesStatusAndRemaining(): void
    {
        $first = RefreshReportModel::finished(50, 30, 10, 3, 2, 5, 40, 7);
        $later = RefreshReportModel::finished(40, 25, 12, 2, 1, 0, 0, 2);

        $sum = $first->plus($later);

        self::assertSame(RefreshReportModel::STATUS_COMPLETED, $sum->status);
        self::assertSame(85, $sum->total);
        self::assertSame(55, $sum->fetched);
        self::assertSame(22, $sum->notModified);
        self::assertSame(5, $sum->failed);
        self::assertSame(3, $sum->throttled);
        self::assertSame(0, $sum->skippedForBudget);
        self::assertSame(0, $sum->remaining);
        self::assertSame(9, $sum->pruned);
    }

    public function testALaterPassThatLeavesFeedsDueKeepsTheSumPartial(): void
    {
        $sum = RefreshReportModel::finished(50, 50, 0, 0, 0, 0, 60, 0)
            ->plus(RefreshReportModel::finished(50, 44, 0, 0, 0, 6, 16, 0));

        self::assertSame(RefreshReportModel::STATUS_PARTIAL, $sum->status);
        self::assertSame(6, $sum->skippedForBudget);
        self::assertSame(16, $sum->remaining);
    }

    public function testAnAbortedLaterPassMakesTheSumAborted(): void
    {
        $sum = RefreshReportModel::finished(50, 50, 0, 0, 0, 0, 60, 0)
            ->plus(RefreshReportModel::aborted(50, 10, 0, 0, 0, 40));

        self::assertTrue($sum->isAborted());
        self::assertSame(60, $sum->fetched);
        self::assertSame(40, $sum->remaining);
        self::assertSame(RunVerdict::Failed, $sum->runVerdict());
    }
}
